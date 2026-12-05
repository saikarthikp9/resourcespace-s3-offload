<?php

require_once __DIR__ . '/naming.php';

function s3a_configure_schema(): void
{
    $tables = (int) ps_value("SELECT COUNT(*) AS value FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name IN
            ('s3_offload_batch', 's3_offload_item', 's3_offload_restore', 's3_offload_restore_history')", [], 0);
    $durationColumn = (int) ps_value("SELECT COUNT(*) AS value FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 's3_offload_restore' AND column_name = 'duration_hours'", [], 0);
    if ($tables !== 4 || $durationColumn !== 1) {
        check_db_structs();
    }
}

function s3a_load_sdk(): void
{
    $root = realpath(dirname(__DIR__, 3));
    $configured = $GLOBALS['s3_offload_autoload']
        ?? (is_file('/app/pkg/s3-offload/vendor/autoload.php')
            ? '/app/pkg/s3-offload/vendor/autoload.php'
            : dirname(dirname(__DIR__, 3)) . '/s3_offload_runtime/vendor/autoload.php');
    $autoload = realpath($configured);
    if ($root === false || $autoload === false || str_starts_with($autoload, $root . '/')) {
        throw new RuntimeException('Install the AWS SDK outside the ResourceSpace web root.');
    }
    require_once $autoload;
    require_once __DIR__ . '/storage.php';
}

function s3a_saved_credentials(): array
{
    $ciphertext = $GLOBALS['s3_offload_credentials_ciphertext'] ?? '';
    if ($ciphertext === '') {
        return [];
    }
    $plaintext = rsDecrypt($ciphertext, 's3_offload_credentials');
    if ($plaintext === false) {
        throw new RuntimeException('Saved AWS credentials could not be read. Enter them again.');
    }
    return json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
}

function s3a_settings_inputs(array $input): array
{
    $text = static function (string $field) use ($input): string {
        if (!is_string($input[$field] ?? '')) {
            throw new DomainException('Enter a text value for each setting.');
        }
        $value = trim($input[$field] ?? '');
        if (strlen($value) > 8192 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new DomainException('One or more settings contain invalid characters.');
        }
        return $value;
    };
    $copies = [];
    foreach (['primary', 'backup'] as $name) {
        foreach (['bucket', 'region', 'prefix'] as $field) {
            $copies[$name][$field] = $text($name . '_' . $field);
        }
    }
    if (($input['backup_enabled'] ?? '') !== '1') {
        unset($copies['backup']);
    }
    $credentials = array_filter([
        'key' => $text('aws_access_key_id'),
        'secret' => $text('aws_secret_access_key'),
        'token' => $text('aws_session_token'),
    ], static fn(string $value): bool => $value !== '');
    if ($credentials !== [] && (!isset($credentials['key'], $credentials['secret'])
        || strlen($credentials['key']) > 128 || strlen($credentials['secret']) > 256)) {
        throw new DomainException('Enter both the AWS access key ID and secret access key, or clear all key fields.');
    }
    $format = $text('path_format') ?: 'date_id';
    if (!isset(s3a_path_formats()[$format])) { throw new DomainException('Choose a valid offload path format.'); }
    return [
        's3_offload_path_format' => $format,
        's3_offload_enabled' => ($input['archive_enabled'] ?? '') === '1',
        's3_offload_copies' => $copies,
        'credentials' => $credentials,
    ];
}

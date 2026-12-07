<?php

require_once __DIR__ . '/bootstrap.php';

function s3a_enabled(): bool
{
    return ($GLOBALS['s3_offload_enabled'] ?? false) === true;
}

function s3a_internal_user(): bool
{
    return (int) ($GLOBALS['userref'] ?? 0) > 0
        && getval('k', '') === ''
        && (!isset($GLOBALS['anonymous_login']) || $GLOBALS['username'] !== $GLOBALS['anonymous_login']);
}

function s3a_can_review(): bool
{
    return s3a_internal_user() && checkperm('i');
}

function s3a_url(string $page = 'archive', array $params = []): string
{
    return $GLOBALS['baseurl'] . '/plugins/s3_offload/pages/' . $page . '.php'
        . ($params === [] ? '' : '?' . http_build_query($params));
}

function s3a_html(string|int $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function s3a_console_url(array $copy): string
{
    if (empty($copy['bucket']) || !isset($copy['key']) || empty($copy['region'])) {
        return '';
    }
    return 'https://s3.console.aws.amazon.com/s3/object/' . rawurlencode((string) $copy['bucket'])
        . '?' . http_build_query(['region' => $copy['region'], 'prefix' => $copy['key']], '', '&', PHP_QUERY_RFC3986);
}

function s3a_download_url(array $resource): string
{
    $base = $GLOBALS['baseurl'];
    $query = http_build_query(['ref' => (int) $resource['ref'], 'size' => '', 'ext' => $resource['file_extension']]);
    if (($GLOBALS['terms_download'] ?? false) || ($GLOBALS['save_as'] ?? false)) {
        return $base . '/pages/terms.php?' . http_build_query([
            'ref' => (int) $resource['ref'], 'url' => $base . '/pages/download_progress.php?' . $query,
        ]);
    }
    return $base . '/pages/' . (($GLOBALS['download_usage'] ?? false) ? 'download_usage.php?' : 'download.php?') . $query;
}

function s3a_row(string $sql, array $params): ?array
{
    return ps_query($sql, $params)[0] ?? null;
}

function s3a_original_path(array $resource): string
{
    if (!empty($resource['file_path']) || !preg_match('/^[a-zA-Z0-9]+$/D', $resource['file_extension'] ?? '')) {
        return '';
    }
    return get_resource_path((int) $resource['ref'], true, '', false, $resource['file_extension']);
}

function s3a_file_identity(string $file): ?array
{
    clearstatcache(true, $file);
    if ($file === '' || is_link($file) || !is_file($file)) {
        return null;
    }
    $stat = @stat($file);
    if ($stat === false) {
        return null;
    }
    return array_intersect_key($stat, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']));
}

function s3a_snapshot(array $resource): ?array
{
    if ((int) $resource['archive'] !== 0 || (int) $resource['has_image'] <= 0) {
        return null;
    }
    $path = s3a_original_path($resource);
    $file = s3a_file_identity($path);
    if ($file === null || $file['size'] <= 0) {
        return null;
    }
    $name = (string) get_data_by_field((int) $resource['ref'], (int) $GLOBALS['filename_field'], true);
    if ($name === '') {
        $name = 'resource-' . $resource['ref'] . '.' . $resource['file_extension'];
    }
    return [
        'file' => $file,
        'modified' => $resource['file_modified'],
        'extension' => $resource['file_extension'],
        'filename' => basename(str_replace('\\', '/', $name)),
    ];
}

function s3a_resource_snapshot(array $snapshot): array
{
    unset($snapshot['_archive']);
    return $snapshot;
}

function s3a_can_download(array $resource): bool
{
    if (!s3a_internal_user()
        || (int) $resource['archive'] !== 0
        || (int) get_resource_access((int) $resource['ref']) !== 0) {
        return false;
    }
    resource_type_config_override((int) $resource['resource_type']);
    return resource_download_allowed((int) $resource['ref'], '', (int) $resource['resource_type'])
        && !check_use_watermark('', (int) $resource['ref']);
}

function s3a_archived(array $resource): ?array
{
    $path = s3a_original_path($resource);
    if ($path === '' || s3a_file_identity($path) !== null) {
        return null;
    }
    return s3a_s3_record($resource);
}

function s3a_s3_record(array $resource): ?array
{
    $items = ps_query("SELECT i.* FROM s3_offload_item i
        JOIN s3_offload_batch b ON b.id = i.batch
        WHERE i.resource = ? AND i.state IN ('verified', 'archived')
        ORDER BY b.reviewed_at DESC", ['i', $resource['ref']]);
    foreach ($items as $item) {
        $snapshot = json_decode($item['snapshot'], true, flags: JSON_THROW_ON_ERROR);
        if ($snapshot['modified'] === $resource['file_modified'] && $snapshot['extension'] === $resource['file_extension']) {
            return $item;
        }
    }
    return null;
}

function s3a_restore_row(array $item): ?array
{
    return s3a_row("SELECT *, (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) AS usable FROM s3_offload_restore
        WHERE batch = ? AND resource = ? AND requester = ?",
        ['s', $item['batch'], 'i', $item['resource'], 'i', $GLOBALS['userref']]);
}

function s3a_configured_stage_dir(): string
{
    $site = substr(hash('sha256', realpath((string) $GLOBALS['storagedir']) ?: $GLOBALS['storagedir']), 0, 16);
    return rtrim($GLOBALS['s3_offload_stage_dir'] ?? sys_get_temp_dir() . '/s3-offload-' . $site, '/');
}

function s3a_stage_dir(): string
{
    $configured = s3a_configured_stage_dir();
    $directory = $configured !== '' && $configured[0] === '/' && !is_link($configured) ? realpath($configured) : false;
    $webRoot = s3a_resourcespace_root();
    $filestore = realpath((string) ($GLOBALS['storagedir'] ?? ''));
    if ($directory === false || $webRoot === false || $filestore === false
        || str_starts_with($directory . '/', $webRoot . '/')
        || str_starts_with($directory . '/', $filestore . '/')
        || !is_dir($directory) || (fileperms($directory) & 0077) !== 0) {
        throw new RuntimeException('Configure a private restore staging directory outside the web root and filestore.');
    }
    return $directory;
}

function s3a_stage_file(string $generation): string
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $generation)) {
        throw new RuntimeException('invalid-restore-generation');
    }
    return s3a_stage_dir() . '/' . $generation . '.download';
}

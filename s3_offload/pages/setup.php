<?php

require_once dirname(__DIR__) . '/include/bootstrap.php';
$resourcespaceRoot = s3a_resourcespace_root();
require $resourcespaceRoot . '/include/boot.php';
require $resourcespaceRoot . '/include/authenticate.php';
require_once dirname(__DIR__) . '/include/common.php';
require_once dirname(__DIR__) . '/include/settings.php';

if (!s3a_internal_user() || !checkperm('a') || !in_array('s3_offload', $plugins, true)) {
    http_response_code(403);
    exit('S3 Offload settings are available to ResourceSpace system administrators.');
}

header('Cache-Control: no-store, private');
$readOnly = $system_read_only ?? false;
if (!$readOnly) {
    s3a_configure_schema();
}
$copies = $s3_offload_copies ?? [];
$enabled = s3a_enabled();
$backupEnabled = isset($copies['backup']);
$pathFormat = $s3_offload_path_format ?? 'date_id';
$testResult = '';
$testError = false;
$credentials = [];
$error = '';
$message = getval('saved', '') === '1' ? 'Settings saved.' : '';

try {
    $credentials = s3a_saved_credentials();
} catch (Throwable $exception) {
    $error = 'The saved credentials could not be read. Enter them again to replace them.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($readOnly || !($CSRF_enabled ?? false) || !isValidCSRFToken(
        (string) ($_POST[$CSRF_token_identifier] ?? ''),
        $usersession
    )) {
        http_response_code(403);
        exit('Reload the page before submitting settings.');
    }

    $action = $_POST['action'] ?? '';
    // Preserve submitted values even when validation fails.
    foreach (['primary', 'backup'] as $role) {
        foreach (['bucket', 'region', 'prefix'] as $field) {
            $value = $_POST[$role . '_' . $field] ?? '';
            $copies[$role][$field] = is_string($value) ? $value : '';
        }
    }
    foreach (['key' => 'aws_access_key_id', 'secret' => 'aws_secret_access_key', 'token' => 'aws_session_token'] as $key => $field) {
        $credentials[$key] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
    }
    $backupEnabled = ($_POST['backup_enabled'] ?? '') === '1';
    $pathFormat = is_string($_POST['path_format'] ?? null) ? $_POST['path_format'] : 'date_id';
    $enabled = ($_POST['archive_enabled'] ?? '') === '1';
    try {
        $settings = s3a_settings_inputs($_POST);
        $destinations = $settings['s3_offload_copies'];
        $submittedCredentials = $settings['credentials'];
        if ($action === 'test' || ($action === 'save' && $enabled)) {
            s3a_load_sdk();
            S3ArchivalStorage::validateDestinations($destinations);
        }
        if ($action === 'test') {
            (new S3ArchivalStorage($destinations, credentials: $submittedCredentials))->testConnection();
            $error = '';
            $testResult = 'Connection successful. The enabled buckets responded. Check that S3 versioning is enabled; this test does not verify it. Save settings to apply these values.';
        } elseif ($action === 'save') {
            unset($settings['credentials']);
            $settings['s3_offload_credentials_ciphertext'] = $submittedCredentials === []
                ? ''
                : rsEncrypt(json_encode($submittedCredentials, JSON_THROW_ON_ERROR), 's3_offload_credentials');
            set_plugin_config('s3_offload', $settings);
            header('Location: ' . s3a_url('setup', ['saved' => '1']), true, 303);
            exit;
        } else {
            throw new DomainException('Choose Save settings or Test connection.');
        }
    } catch (DomainException | RuntimeException $exception) {
        if ($action === 'test') {
            $testResult = $exception->getMessage();
            $testError = true;
        } else {
            $error = $exception->getMessage();
        }
    }
}

include $resourcespaceRoot . '/include/header.php';
?>
<div class="BasicsBox">
    <h1>S3 Offload settings</h1>
    <?php if ($message !== '') { ?><p role="status"><?= s3a_html($message) ?></p><?php } ?>
    <?php if ($error !== '') { ?><p role="alert"><?= s3a_html($error) ?></p><?php } ?>
    <?php if ($testResult !== '') { ?><p role="<?= $testError ? 'alert' : 'status' ?>"><?= s3a_html($testResult) ?></p><?php } ?>
    <?php if ($readOnly) { ?><p>ResourceSpace is in read-only mode.</p><?php } ?>
    <form action="<?= s3a_html(s3a_url('setup')) ?>" method="post" autocomplete="off">
        <?php generateFormToken('s3_offload_settings'); ?>
        <fieldset>
            <legend>S3 offload</legend>
            <p><label><input type="checkbox" name="archive_enabled" value="1" <?= $enabled ? 'checked' : '' ?>> <strong>Enable S3 offload</strong></label></p>
            <p>When enabled, approved originals can be transferred to the configured S3 storage.</p>
        </fieldset>
        <p>Offloaded originals are removed from active storage after the configured S3 copies are verified.</p>
        <?php foreach (['primary' => 'Primary S3 bucket', 'backup' => 'Optional second copy'] as $role => $label) { ?>
            <?php if ($role === 'backup') { ?><p><label><input type="checkbox" id="backup_enabled" name="backup_enabled" value="1" aria-controls="backup_fields" <?= $backupEnabled ? 'checked' : '' ?>> Store a second copy in another bucket</label></p><?php } ?>
            <fieldset <?= $role === 'backup' ? 'id="backup_fields"' : '' ?>>
                <legend><?= s3a_html($label) ?></legend>
                <p><?= $role === 'primary' ? 'The main location used to retrieve offloaded originals. S3 bucket versioning must be enabled.' : 'An independent recovery copy if the primary is unavailable. Requires S3 Object Lock and default retention. Without it, only one S3 copy remains.' ?></p>
                <?php foreach (['bucket' => 'Bucket name', 'region' => 'AWS region', 'prefix' => 'Path in bucket (optional)'] as $field => $label) {
                    $id = $role . '_' . $field;
                    ?>
                    <div class="Question">
                        <label for="<?= s3a_html($id) ?>"><?= s3a_html($label) ?></label>
                        <input type="text" class="stdwidth" id="<?= s3a_html($id) ?>" name="<?= s3a_html($id) ?>"
                               value="<?= s3a_html($copies[$role][$field] ?? '') ?>" <?= $field === 'prefix' ? 'aria-describedby="' . s3a_html($id) . '_help"' : '' ?> spellcheck="false" autocapitalize="none"
>
                        <?php if ($field === 'prefix') { ?><p id="<?= s3a_html($id) ?>_help">Example: <code>photos/offload</code>. Leave blank to use the bucket root. The plugin creates its own offload folder beneath this path.</p><?php } ?>
                        <div class="clearerleft"></div>
                    </div>
                <?php } ?>
            </fieldset>
        <?php } ?>
        <fieldset>
            <legend>S3 offload file paths</legend>
            <p>Choose how new offload requests are named in both enabled buckets. Paths are below the bucket path and <code>s3-offload/</code>. Existing requests keep their original paths. Dates use UTC and the request date.</p>
            <div class="Listview" role="region" tabindex="0" aria-label="Offload path options" style="overflow-x:auto">
                <table class="ListviewStyle">
                    <thead><tr><th scope="col">Choose</th><th scope="col">Format and example</th><th scope="col">Benefits</th><th scope="col">Considerations</th></tr></thead>
                    <tbody>
                    <?php foreach (s3a_path_formats() as $value => [$title, $example, $pros, $cons]) { ?>
                        <tr><td><input type="radio" name="path_format" id="path_<?= s3a_html($value) ?>" value="<?= s3a_html($value) ?>" <?= $pathFormat === $value ? 'checked' : '' ?>></td>
                            <th scope="row"><label for="path_<?= s3a_html($value) ?>"><?= s3a_html($title) ?></label><br><code><?= s3a_html($example) ?></code></th>
                            <td><?= s3a_html($pros) ?></td><td><?= s3a_html($cons) ?></td></tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
            <p>If a name is already in use, a suffix is added to avoid replacing it. Collection names are captured when the request is created. File and folder characters may be simplified for compatibility.</p>
        </fieldset>
        <fieldset>
            <legend>AWS credentials</legend>
            <p>Use one identity with access to every enabled bucket. Leave the key fields blank to use the server’s AWS credentials.</p>
            <?php foreach ([
                'key' => ['aws_access_key_id', 'Access key ID'],
                'secret' => ['aws_secret_access_key', 'Secret access key'],
                'token' => ['aws_session_token', 'Session token (optional)'],
            ] as $key => [$id, $label]) { ?>
                <div class="Question">
                    <label for="<?= s3a_html($id) ?>"><?= s3a_html($label) ?></label>
                    <input type="text" class="stdwidth" id="<?= s3a_html($id) ?>" name="<?= s3a_html($id) ?>"
                           value="<?= s3a_html($credentials[$key] ?? '') ?>" spellcheck="false" autocapitalize="none">
                    <div class="clearerleft"></div>
                </div>
            <?php } ?>
        </fieldset>

        <div class="QuestionSubmit">
            <button type="submit" name="action" value="test" <?= $readOnly ? 'disabled' : '' ?>>Test connection</button>
            <button type="submit" name="action" value="save" <?= $readOnly ? 'disabled' : '' ?>>Save settings</button>
        </div>
    </form>
</div>
<script src="<?= s3a_html($baseurl . '/plugins/s3_offload/pages/setup.js') ?>" defer></script>
<?php include $resourcespaceRoot . '/include/footer.php'; ?>

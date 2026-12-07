<?php

$source = dirname(__DIR__) . '/s3_offload';
$work = sys_get_temp_dir() . '/s3-offload-paths-' . bin2hex(random_bytes(8));
$root = $work . '/site';
$plugin = $root . '/plugins/s3_offload';
mkdir($root . '/include', 0700, true);
mkdir($root . '/plugins', 0700, true);
mkdir($work . '/private/vendor', 0700, true);
file_put_contents($root . '/include/boot.php', '<?php function CheckDBStruct($path) { echo "schema-ok\\n"; }');
exec('cp -R ' . escapeshellarg($source) . ' ' . escapeshellarg($plugin), $unused, $status);
if ($status !== 0) { throw new RuntimeException('Could not prepare plugin fixture.'); }
file_put_contents($work . '/private/vendor/autoload.php', '<?php $GLOBALS["sdk_loaded"] = true;');
mkdir($root . '/filestore', 0700);
mkdir($work . '/stage', 0700);
mkdir($root . '/unsafe', 0700);
file_put_contents($root . '/unsafe/autoload.php', '<?php');

function run_case(string $code, bool $success, string $expected): void
{
    $command = escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($code) . ' 2>&1';
    exec($command, $output, $status);
    $text = implode("\n", $output);
    if (($status === 0) !== $success || !str_contains($text, $expected)) {
        throw new RuntimeException("Unexpected path test result: $text");
    }
}

try {
    $boot = var_export($plugin . '/include/bootstrap.php', true);
    run_case("require $boot; echo s3a_resourcespace_root();", true, $root);
    $installer = escapeshellarg($plugin . '/tools/install.php');
    exec(escapeshellarg(PHP_BINARY) . " $installer 2>&1", $output, $status);
    if ($status !== 0 || !str_contains(implode("\n", $output), 'schema-ok')) {
        throw new RuntimeException('Direct CLI installation failed.');
    }
    rename($plugin, $work . '/relocated');
    symlink($work . '/relocated', $plugin);
    run_case("require $boot; echo s3a_resourcespace_root();", false, 'ResourceSpace root not found');
    file_put_contents($work . '/relocated/bootstrap.local.php', '<?php return ' . var_export($root, true) . ';');
    run_case("require $boot; echo s3a_resourcespace_root();", true, $root);
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . " $installer 2>&1", $output, $status);
    if ($status !== 0 || !str_contains(implode("\n", $output), 'schema-ok')) {
        throw new RuntimeException('Relocated CLI installation failed.');
    }
    mkdir($work . '/s3_offload_runtime');
    symlink($work . '/private/vendor', $work . '/s3_offload_runtime/vendor');
    $settings = var_export($plugin . '/include/settings.php', true);
    $common = var_export($plugin . '/include/common.php', true);
    $private = var_export($work . '/private/vendor/autoload.php', true);
    $unsafe = var_export($root . '/unsafe/autoload.php', true);
    run_case("require $settings; s3a_load_sdk(); echo !empty(\$GLOBALS['sdk_loaded']) ? 'loaded' : 'missing';", true, 'loaded');
    run_case("require $settings; \$GLOBALS['s3_offload_autoload']=$private; s3a_load_sdk(); echo !empty(\$GLOBALS['sdk_loaded']) ? 'loaded' : 'missing';", true, 'loaded');
    run_case("require $settings; \$GLOBALS['s3_offload_autoload']=$unsafe; s3a_load_sdk();", false, 'outside the ResourceSpace web root');
    $store = var_export($root . '/filestore', true);
    $stage = var_export($work . '/stage', true);
    $unsafeDir = var_export($root . '/unsafe', true);
    run_case("require $common; \$GLOBALS['storagedir']=$store; \$GLOBALS['s3_offload_stage_dir']=$stage; echo s3a_stage_dir();", true, $work . '/stage');
    run_case("require $common; \$GLOBALS['storagedir']=$store; \$GLOBALS['s3_offload_stage_dir']=$unsafeDir; s3a_stage_dir();", false, 'private restore staging');
    file_put_contents($work . '/relocated/bootstrap.local.php', "<?php return 'relative/path';");
    run_case("require $boot; s3a_resourcespace_root();", false, 'absolute ResourceSpace root');
    echo "Portable path checks passed.\n";
} finally {
    exec('rm -rf ' . escapeshellarg($work));
}

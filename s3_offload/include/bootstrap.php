<?php

/** Resolve ResourceSpace before loading its configuration, including for symlinked plugins. */
function s3a_resourcespace_root(): string
{
    static $root = null;
    if ($root !== null) {
        return $root;
    }
    $plugin = dirname(__DIR__);
    $config = $plugin . '/bootstrap.local.php';
    $candidate = is_file($config) ? require $config : dirname($plugin, 2);
    if (!is_string($candidate) || $candidate === '' || $candidate[0] !== '/') {
        throw new RuntimeException('S3 Offload: set an absolute ResourceSpace root in bootstrap.local.php.');
    }
    $resolved = realpath($candidate);
    if ($resolved === false || !is_file($resolved . '/include/boot.php')) {
        throw new RuntimeException('S3 Offload: ResourceSpace root not found; set it in bootstrap.local.php.');
    }
    return $root = $resolved;
}

<?php

final class S3ArchivalChanged extends RuntimeException
{
}

function s3a_work_item(array $item, S3ArchivalStorage $storage): void
{
    $ref = (int) $item['resource'];
    $expected = json_decode($item['snapshot'], true, flags: JSON_THROW_ON_ERROR);
    $archive = $expected['_archive'] ?? null;
    $resource = get_resource_data($ref, false);
    if (!is_array($resource) || (int) $resource['archive'] !== 0
        || $expected['modified'] !== $resource['file_modified'] || $expected['extension'] !== $resource['file_extension']) {
        throw new S3ArchivalChanged('Original metadata changed.');
    }

    $file = s3a_original_path($resource);
    $root = realpath((string) $GLOBALS['storagedir']);
    $parent = $file === '' ? false : realpath(dirname($file));
    if ($root === false || $parent === false || !str_starts_with($parent . '/', rtrim($root, '/') . '/')) {
        throw new S3ArchivalChanged('Original is outside the managed filestore.');
    }
    // Keep the held original in the same directory so rename is atomic across the supported filestore.
    $held = $parent . '/.ia-' . $item['batch'] . '-' . $ref . '.hold';

    if ($item['state'] === 'queued') {
        if (s3a_snapshot($resource) !== s3a_resource_snapshot($expected)) {
            throw new S3ArchivalChanged('Original changed before transfer.');
        }
        $checksum = hash_file('sha256', $file);
        if ($checksum === false || s3a_file_identity($file) !== $expected['file']) {
            throw new S3ArchivalChanged('Original changed while computing its checksum.');
        }
        $key = 's3-offload/' . $item['batch'] . '/' . $ref . '/original';
        if ($archive !== null) {
            if (empty($archive['key'])) {
                $archive['key'] = $storage->chooseKey($archive, $expected['filename'], $ref, $item['batch']);
                $expected['_archive'] = $archive;
                ps_query('UPDATE s3_offload_item SET snapshot = ? WHERE batch = ? AND resource = ?',
                    ['s', json_encode($expected, JSON_THROW_ON_ERROR), 's', $item['batch'], 'i', $ref]);
            }
            $key = $archive['key'];
        }
        $manifest = [
            'schema' => 1,
            'batch' => $item['batch'],
            'resource' => $ref,
            'filename' => $expected['filename'],
            'extension' => $expected['extension'],
            'file_modified' => $expected['modified'],
            'bytes' => $expected['file']['size'],
            'sha256' => $checksum,
        ];
        $dimensions = s3a_row('SELECT width, height, file_size, resolution, unit FROM resource_dimensions WHERE resource = ?', ['i', $ref]);
        if ($dimensions !== null) { $manifest['file_info'] = $dimensions; }
        if ($archive !== null) { $manifest['path_format'] = $archive['format']; }
        $receipt = $storage->store($key, $file, $manifest);
        ps_query("UPDATE s3_offload_item SET state = 'verified', receipt = ?, failure = NULL
            WHERE batch = ? AND resource = ?",
            ['s', json_encode($receipt, JSON_THROW_ON_ERROR), 's', $item['batch'], 'i', $ref]);
    } else {
        $receipt = json_decode($item['receipt'], true, flags: JSON_THROW_ON_ERROR);
    }

    $original = s3a_file_identity($file);
    $quarantine = s3a_file_identity($held);
    if ($quarantine === null && $original !== null) {
        if ($original !== $expected['file']) {
            throw new S3ArchivalChanged('Original changed before local cleanup.');
        }
        if (!@rename($file, $held)) {
            throw new RuntimeException('Unable to hold the original for local cleanup.');
        }
        $quarantine = s3a_file_identity($held);
        if ($quarantine === null) {
            throw new RuntimeException('Original hold could not be confirmed.');
        }
    }

    if ($quarantine !== null) {
        // Confirm the file that was actually moved. A concurrent replacement must never be deleted.
        if ($quarantine['ino'] !== $expected['file']['ino']
            || $quarantine['dev'] !== $expected['file']['dev']
            || $quarantine['size'] !== $receipt['bytes']
            || hash_file('sha256', $held) !== $receipt['sha256']) {
            if (s3a_file_identity($file) === null && @link($held, $file)) {
                @unlink($held);
            }
            throw new S3ArchivalChanged('Held original differs from the verified S3 copy.');
        }
        if (!@unlink($held)) {
            throw new RuntimeException('Unable to remove the verified held original.');
        }
    }

    // If a previous run crashed after unlink, the verified receipt remains sufficient to finalize.
    ps_query("UPDATE s3_offload_item SET state = 'archived', failure = NULL WHERE batch = ? AND resource = ?",
        ['s', $item['batch'], 'i', $ref]);
}

function s3a_work_restore(array $work, S3ArchivalStorage $storage): void
{
    $target = s3a_stage_file($work['generation']);
    $temporary = $target . '.part';
    $key = ['s', $work['batch'], 'i', $work['resource'], 'i', $work['requester'], 's', $work['generation']];
    $where = 'WHERE batch = ? AND resource = ? AND requester = ? AND generation = ?';
    $receipt = json_decode($work['receipt'], true, flags: JSON_THROW_ON_ERROR);
    $free = disk_free_space(dirname($target));
    if ($free === false || $free < $receipt['bytes']) {
        throw new RuntimeException('Insufficient space in the restore staging directory.');
    }

    try {
        if (!$storage->retrieve($receipt, $temporary)) {
            ps_query("UPDATE s3_offload_restore SET state = 'waiting',
                next_attempt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) $where", $key);
            return;
        }
        if ((int) $work['duration_hours'] === 0) {
            $resource = get_resource_data((int) $work['resource'], false);
            if (!is_array($resource) || (int) $resource['archive'] !== 0
                || ($resource['file_modified'] ?? null) !== ($receipt['file_modified'] ?? null)
                || ($resource['file_extension'] ?? null) !== ($receipt['extension'] ?? null)) {
                throw new S3ArchivalChanged('Resource changed before restore.');
            }
            $original = s3a_original_path($resource);
            $root = realpath((string) $GLOBALS['storagedir']);
            $parent = $original === '' ? false : realpath(dirname($original));
            if ($root === false || $parent === false || !str_starts_with($parent . '/', rtrim($root, '/') . '/')) {
                throw new RuntimeException('Original path is outside the managed filestore.');
            }
            $publish = tempnam($parent, '.s3-restore-');
            if ($publish === false) { throw new RuntimeException('Unable to create a restore file.'); }
            try {
                if (!copy($temporary, $publish) || hash_file('sha256', $publish) !== $receipt['sha256']
                    || !chmod($publish, 0640)) {
                    throw new RuntimeException('Unable to prepare the verified original.');
                }
                $current = get_resource_data((int) $work['resource'], false);
                if (!is_array($current) || (int) $current['archive'] !== 0
                    || ($current['file_modified'] ?? null) !== ($receipt['file_modified'] ?? null)
                    || ($current['file_extension'] ?? null) !== ($receipt['extension'] ?? null)
                    || s3a_original_path($current) !== $original) {
                    throw new S3ArchivalChanged('Resource changed before publication.');
                }
                // link() publishes atomically and fails if another file already exists.
                if (!@link($publish, $original)) {
                    $existing = s3a_file_identity($original);
                    if ($existing === null || $existing['size'] !== (int) $receipt['bytes']
                        || hash_file('sha256', $original) !== $receipt['sha256']) {
                        throw new S3ArchivalChanged('Original path is already occupied.');
                    }
                }
            } finally {
                @unlink($publish);
            }
            // A previous plugin version may have left a private never-expiring copy.
            if (is_file($target)) { @unlink($target); }
        } elseif (!chmod($temporary, 0600) || !touch($temporary) || !rename($temporary, $target)) {
            throw new RuntimeException('Unable to publish the verified restore.');
        }
        ps_query("UPDATE s3_offload_restore SET state = 'ready',
            expires_at = IF(duration_hours = 0, NULL, DATE_ADD(UTC_TIMESTAMP(), INTERVAL duration_hours HOUR)) $where", $key);
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

function s3a_worker(): void
{
    $directory = s3a_configured_stage_dir();
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the private restore directory.');
    }
    $stage = s3a_stage_dir();
    $lock = fopen($stage . '/worker.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Unable to open the offload worker lock.');
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return;
    }

    try {
        // Older versions staged never-expiring requests privately. Queue those for
        // publication to the filestore; completed shared restores already have a local file.
        $legacy = ps_query("SELECT r.batch, r.resource, r.requester, r.generation
            FROM s3_offload_restore r JOIN s3_offload_item i ON i.batch = r.batch AND i.resource = r.resource
            WHERE r.state = 'ready' AND r.duration_hours = 0 AND i.state IN ('verified', 'archived')");
        foreach ($legacy as $old) {
            $resource = get_resource_data((int) $old['resource'], false);
            if (is_array($resource) && s3a_archived($resource) !== null
                && s3a_file_identity(s3a_stage_file($old['generation'])) !== null) {
                ps_query("UPDATE s3_offload_restore SET state = 'queued', next_attempt = UTC_TIMESTAMP()
                    WHERE batch = ? AND resource = ? AND requester = ? AND generation = ? AND state = 'ready'",
                    ['s', $old['batch'], 'i', $old['resource'], 'i', $old['requester'], 's', $old['generation']]);
            }
        }
        $expired = ps_query("SELECT generation FROM s3_offload_restore
            WHERE state = 'ready' AND expires_at <= UTC_TIMESTAMP() LIMIT 500");
        foreach ($expired as $restore) {
            $path = s3a_stage_file($restore['generation']);
            if (!is_file($path) || @unlink($path)) {
                ps_query("UPDATE s3_offload_restore SET state = 'expired'
                    WHERE generation = ? AND state = 'ready'", ['s', $restore['generation']]);
            }
        }
        foreach (glob($stage . '/*.download*') ?: [] as $path) {
            if (preg_match('/^[a-f0-9]{32}\.download(?:\.part)?$/D', basename($path))
                && is_file($path) && filemtime($path) < time() - 90000) {
                $generation = substr(basename($path), 0, 32);
                $active = s3a_row("SELECT generation FROM s3_offload_restore
                    WHERE generation = ? AND state = 'ready' AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())", ['s', $generation]);
                if ($active === null) { @unlink($path); }
            }
        }

        $storage = new S3ArchivalStorage($GLOBALS['s3_offload_copies'] ?? [], credentials: s3a_saved_credentials());
        $items = ps_query("SELECT i.* FROM s3_offload_item i JOIN s3_offload_batch b ON b.id = i.batch
            WHERE b.state = 'approved' AND i.state IN ('queued', 'verified') AND i.failure IS NULL
            ORDER BY b.reviewed_at, i.batch, i.resource LIMIT 20");
        foreach ($items as $item) {
            try {
                s3a_work_item($item, $storage);
            } catch (Throwable $exception) {
                $current = s3a_row('SELECT state FROM s3_offload_item WHERE batch = ? AND resource = ?',
                    ['s', $item['batch'], 'i', $item['resource']]);
                $verified = ($current['state'] ?? '') === 'verified';
                $changed = $exception instanceof S3ArchivalChanged;
                ps_query('UPDATE s3_offload_item SET state = ?, failure = ? WHERE batch = ? AND resource = ?',
                    ['s', $verified ? 'verified' : ($changed ? 'changed' : 'failed'),
                        's', $changed ? 'original_changed' : ($verified ? 'cleanup' : 'transfer'),
                        's', $item['batch'], 'i', $item['resource']]);
                error_log("S3 Offload {$item['batch']}/{$item['resource']}: " . get_class($exception)
                    . ($exception instanceof \Aws\Exception\AwsException ? ' ' . $exception->getAwsErrorCode() : ''));
            }
        }
        $restores = ps_query("SELECT r.*, i.receipt FROM s3_offload_restore r
            JOIN s3_offload_item i ON i.batch = r.batch AND i.resource = r.resource
            WHERE r.state IN ('queued', 'waiting') AND r.next_attempt <= UTC_TIMESTAMP()
                AND i.state IN ('verified', 'archived')
            ORDER BY r.next_attempt, r.requested_at LIMIT 20");
        foreach ($restores as $restore) {
            try {
                s3a_work_restore($restore, $storage);
            } catch (Throwable $exception) {
                ps_query("UPDATE s3_offload_restore SET state = 'failed'
                    WHERE batch = ? AND resource = ? AND requester = ? AND generation = ?",
                    ['s', $restore['batch'], 'i', $restore['resource'], 'i', $restore['requester'], 's', $restore['generation']]);
                error_log("S3 Offload restore {$restore['resource']}: " . get_class($exception)
                    . ($exception instanceof \Aws\Exception\AwsException ? ' ' . $exception->getAwsErrorCode() : ''));
            }
        }
    } finally {
        fclose($lock);
    }
}

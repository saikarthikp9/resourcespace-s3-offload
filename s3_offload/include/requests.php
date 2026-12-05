<?php

require_once __DIR__ . '/naming.php';

function s3a_selection(int $collection): array
{
    if ($collection <= 0 || !collection_readable($collection)) {
        throw new DomainException('This collection is unavailable.');
    }
    $refs = get_collection_resources($collection);
    if (count($refs) > 500) {
        throw new DomainException('Use a collection of 500 resources or fewer for one request.');
    }
    $selection = [];
    foreach ($refs as $ref) {
        $resource = get_resource_data((int) $ref);
        if (!is_array($resource) || !s3a_can_download($resource)) {
            continue;
        }
        $snapshot = s3a_snapshot($resource);
        if ($snapshot !== null) {
            $selection[(int) $ref] = $snapshot;
        }
    }
    return $selection;
}

function s3a_resource_selection(int $ref): array
{
    $resource = $ref > 0 ? get_resource_data($ref) : null;
    if (!is_array($resource) || !s3a_can_download($resource)) {
        throw new DomainException('This resource is unavailable.');
    }
    $snapshot = s3a_snapshot($resource);
    return $snapshot === null ? [] : [$ref => $snapshot];
}

function s3a_selection_token(int $collection, array $selection, string $nonce): string
{
    $key = (string) ($GLOBALS['usersession'] ?? '');
    if ($key === '') {
        throw new DomainException('Sign in again to submit an offload request.');
    }
    return hash_hmac('sha256', json_encode([$collection, $selection, $nonce], JSON_THROW_ON_ERROR), $key);
}

function s3a_create_batch(string $batch, int $collection, array $selection, bool $approve): string
{
    $user = (int) $GLOBALS['userref'];
    $reviewed = $approve ? 'UTC_TIMESTAMP()' : 'NULL';

    ps_query('START TRANSACTION', reconnect: false);
    try {
        ps_query("INSERT INTO s3_offload_batch (id, collection, requester, approver, state, reviewed_at)
            VALUES (?, ?, ?, NULL, 'building', NULL) ON DUPLICATE KEY UPDATE id = id",
            ['s', $batch, 'i', $collection, 'i', $user], reconnect: false);
        $record = ps_query('SELECT state, requester FROM s3_offload_batch WHERE id = ? FOR UPDATE',
            ['s', $batch], logthis: 1, reconnect: false)[0];
        if ((int) $record['requester'] !== $user) {
            throw new DomainException('Reload the selection and submit a new request.');
        }
        if ($record['state'] === 'building') {
            $format = $GLOBALS['s3_offload_path_format'] ?? 'date_id';
            if (!isset(s3a_path_formats()[$format])) { throw new DomainException('Choose a valid offload path format.'); }
            $collectionName = (string) ps_value('SELECT name AS value FROM collection WHERE ref = ?', ['i', $collection], '');
            foreach ($selection as $ref => $snapshot) {
                $snapshot['_archive'] = ['format' => $format, 'date' => gmdate('Y-m-d'), 'collection' => $collectionName];
                ps_query('INSERT INTO s3_offload_item (batch, resource, snapshot) VALUES (?, ?, ?)',
                    ['s', $batch, 'i', $ref, 's', json_encode($snapshot, JSON_THROW_ON_ERROR)], reconnect: false);
            }
            ps_query("UPDATE s3_offload_batch SET state = ?, approver = NULLIF(?, 0), reviewed_at = $reviewed
                WHERE id = ?", ['s', $approve ? 'approved' : 'pending', 'i', $approve ? $user : 0, 's', $batch],
                reconnect: false);
        }
        ps_query('COMMIT', reconnect: false);
    } catch (Throwable $exception) {
        ps_query('ROLLBACK', reconnect: false);
        throw $exception;
    }
    return $batch;
}

function s3a_batch_items(string $batch): array
{
    return ps_query('SELECT * FROM s3_offload_item WHERE batch = ? ORDER BY resource', ['s', $batch]);
}

function s3a_review(string $batch, bool $approve): void
{
    if ($approve) {
        $items = s3a_batch_items($batch);
        if ($items === []) {
            throw new DomainException('This request has no resources.');
        }
        foreach ($items as $item) {
            $resource = get_resource_data((int) $item['resource'], false);
            if (!is_array($resource) || !s3a_can_download($resource)
                || s3a_snapshot($resource) !== s3a_resource_snapshot(json_decode($item['snapshot'], true, flags: JSON_THROW_ON_ERROR))) {
                throw new DomainException('A resource is unavailable or its original changed. Reject this request and submit a fresh selection.');
            }
        }
    }
    ps_query("UPDATE s3_offload_batch SET state = ?, approver = ?, reviewed_at = UTC_TIMESTAMP()
        WHERE id = ? AND state = 'pending'",
        ['s', $approve ? 'approved' : 'rejected', 'i', $GLOBALS['userref'], 's', $batch]);
}

function s3a_queue_restore(array $item, int $durationHours): void
{
    if ($durationHours < 0 || $durationHours > 87600) {
        throw new DomainException('Choose a duration between 1 and 87600 hours, or never expire.');
    }
    // An already queued or usable request is left alone, including concurrent double-clicks.
    $params = ['s', $item['batch'], 'i', $item['resource'], 'i', $GLOBALS['userref']];
    ps_query('START TRANSACTION', reconnect: false);
    try {
        ps_query('SELECT generation FROM s3_offload_restore WHERE batch = ? AND resource = ? AND requester = ? FOR UPDATE', $params, reconnect: false);
        ps_query("INSERT IGNORE INTO s3_offload_restore_history
            (generation, batch, resource, requester, state, requested_at, expires_at)
            SELECT generation, batch, resource, requester,
                IF(state = 'ready' AND expires_at <= UTC_TIMESTAMP(), 'expired', state), requested_at, expires_at
            FROM s3_offload_restore WHERE batch = ? AND resource = ? AND requester = ?
                AND (state IN ('failed', 'expired') OR (state = 'ready' AND expires_at <= UTC_TIMESTAMP()))", $params, reconnect: false);
        ps_query("INSERT INTO s3_offload_restore (batch, resource, requester, generation, duration_hours)
        VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE
        duration_hours = IF(state IN ('failed', 'expired') OR (state = 'ready' AND expires_at <= UTC_TIMESTAMP()), VALUES(duration_hours), duration_hours),
        generation = IF(state IN ('failed', 'expired') OR (state = 'ready' AND expires_at <= UTC_TIMESTAMP()), VALUES(generation), generation),
        requested_at = IF(state IN ('failed', 'expired') OR (state = 'ready' AND expires_at <= UTC_TIMESTAMP()), UTC_TIMESTAMP(), requested_at),
        next_attempt = IF(state IN ('failed', 'expired') OR (state = 'ready' AND expires_at <= UTC_TIMESTAMP()), UTC_TIMESTAMP(), next_attempt),
        expires_at = IF(state IN ('failed', 'expired') OR (state = 'ready' AND expires_at <= UTC_TIMESTAMP()), NULL, expires_at),
        state = IF(generation = VALUES(generation), 'queued', state)",
            [...$params, 's', bin2hex(random_bytes(16)), 'i', $durationHours], reconnect: false);
        ps_query('COMMIT', reconnect: false);
    } catch (Throwable $exception) {
        ps_query('ROLLBACK', reconnect: false);
        throw $exception;
    }
}

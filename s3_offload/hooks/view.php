<?php

require_once dirname(__DIR__) . '/include/common.php';

function HookS3_offloadViewAfterresourceactions2(): void
{
    global $resource;
    if (!s3a_enabled() || !is_array($resource) || !s3a_can_download($resource)) {
        return;
    }
    if (s3a_archived($resource) === null && s3a_snapshot($resource) !== null) {
        echo '<li><a href="' . s3a_html(s3a_url('archive', ['resource' => (int) $resource['ref']])) . '"><i class="icon-upload"></i>&nbsp;Move original to S3</a></li>';
    }
}

// The standard offline request does not retrieve plugin-managed S3 originals.
function HookS3_offloadViewResourcerequest(): bool
{
    global $resource;
    return s3a_enabled() && is_array($resource) && s3a_archived($resource) !== null;
}

// Add rows to ResourceSpace's existing File information table.
function HookS3_offloadViewAdditionalresourcetools2(array $resource, $access): void
{
    if (!s3a_enabled() || !s3a_can_download($resource)) {
        return;
    }
    $item = s3a_s3_record($resource);
    if ($item === null) {
        return;
    }
    $receipt = json_decode((string) ($item['receipt'] ?? ''), true);
    $copies = is_array($receipt['copies'] ?? null) ? $receipt['copies'] : [];
    $snapshot = json_decode((string) $item['snapshot'], true) ?: [];
    $dimensions = $receipt['file_info'] ?? s3a_row('SELECT width, height, file_size, resolution, unit FROM resource_dimensions WHERE resource = ?', ['i', $resource['ref']]);
    $extension = strtoupper((string) $resource['file_extension']);
    echo '<tr class="DownloadDBlend"><td class="DownloadFileName"><h2>S3: Original ' . s3a_html($extension) . ' File</h2>';
    if ((int) ($dimensions['width'] ?? 0) > 0 && (int) ($dimensions['height'] ?? 0) > 0 && function_exists('get_size_info')) {
        $size = $dimensions + ['extension' => $resource['file_extension']];
        echo get_size_info($size);
    }
    $bytes = (int) ($dimensions['file_size'] ?? $snapshot['file']['size'] ?? 0);
    if ($bytes > 0) { echo '<p>' . formatfilesize($bytes) . '</p>'; }
    echo '</td><td class="DownloadButton">';
    foreach ($copies as $name => $copy) {
        $consoleUrl = is_array($copy) ? s3a_console_url($copy) : '';
        if ($consoleUrl !== '') {
            echo '<a href="' . s3a_html($consoleUrl) . '" target="_blank" rel="noopener noreferrer">'
                . s3a_html($name === 'primary' ? 'Open S3' : 'Open ' . (string) $name . ' in S3') . '</a>';
        }
    }
    if (s3a_archived($resource) !== null) {
        echo '<a href="' . s3a_html(s3a_url('restore', ['resource' => (int) $resource['ref']])) . '">Retrieve</a>';
    }
    echo '</td></tr>';

    $restore = s3a_restore_row($item);
    $ready = false;
    if (($restore['state'] ?? '') === 'ready' && (int) $restore['usable'] === 1) {
        try {
            $ready = s3a_file_identity(s3a_stage_file($restore['generation'])) !== null;
        } catch (RuntimeException $exception) {
            $ready = false;
        }
    }
    if ($restore !== null && !((int) $restore['duration_hours'] === 0 && s3a_archived($resource) === null)) {
    $status = match ($restore['state']) {
        'queued' => 'Queued',
        'waiting' => 'Retrieving from S3',
        'ready' => $ready ? ($restore['expires_at'] === null ? 'Ready — never expires' : 'Ready until ' . $restore['expires_at'] . ' UTC') : ((int) $restore['usable'] === 1 ? 'Copy unavailable' : 'Expired'),
        'failed' => 'Retrieval failed',
        'expired' => 'Expired',
        default => 'Unavailable',
    };
    echo '<tr class="DownloadDBlend"><td class="DownloadFileName"><h2>Copy: Original ' . s3a_html($extension) . ' File</h2><p>Requested ' . s3a_html($restore['requested_at']) . ' UTC<br>' . s3a_html($status) . '</p></td>';
    echo '<td class="DownloadButton"><a href="' . s3a_html($ready ? s3a_download_url($resource) : s3a_url('restore', ['resource' => (int) $resource['ref']])) . '">'
        . s3a_html($ready ? 'Download' : (in_array($restore['state'], ['queued', 'waiting'], true) ? 'Check status' : 'Retrieve')) . '</a></td></tr>';
    }
    $history = ps_query("SELECT requested_at, expires_at, state FROM s3_offload_restore_history
        WHERE resource = ? AND requester = ?
        UNION ALL SELECT requested_at, expires_at, state FROM s3_offload_restore
        WHERE resource = ? AND requester = ? AND batch <> ? ORDER BY requested_at DESC",
        ['i', $resource['ref'], 'i', $GLOBALS['userref'], 'i', $resource['ref'], 'i', $GLOBALS['userref'], 's', $item['batch']]);
    foreach ($history as $previous) {
        $description = ucfirst($previous['state']);
        if ($previous['expires_at'] !== null) {
            $description .= ' · Expiry ' . $previous['expires_at'] . ' UTC';
        }
        echo '<tr class="DownloadDBlend"><td class="DownloadFileName" colspan="2"><h2>Previous retrieval request</h2><p>Requested '
            . s3a_html($previous['requested_at']) . ' UTC · ' . s3a_html($description) . '</p></td></tr>';
    }
}

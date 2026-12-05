<?php

require_once dirname(__DIR__) . '/include/common.php';

function HookS3_offloadDownloadModifydownloadpath2($downloadExtra): string
{
    global $resource_data, $size, $alternative, $path, $ext, $page, $snapshot_frame, $use_watermark,
        $override_temp_key, $download_temp_key, $noattach;

    // Core has already checked the original-download permission and any applicable terms.
    if (!s3a_enabled() || !is_array($resource_data) || $size !== '' || (int) $alternative !== -1
        || (int) $page !== 1 || (int) $snapshot_frame !== 0 || $use_watermark || $noattach
        || $override_temp_key !== '' || $download_temp_key !== ''
        || $ext !== $resource_data['file_extension'] || is_file($path)
        || !s3a_can_download($resource_data)) {
        return '';
    }
    $item = s3a_archived($resource_data);
    if ($item === null) {
        return '';
    }
    $restore = s3a_restore_row($item);
    if ($restore === null || $restore['state'] !== 'ready' || (int) $restore['usable'] !== 1) {
        return '';
    }
    try {
        $staged = s3a_stage_file($restore['generation']);
        return s3a_file_identity($staged) !== null ? $staged : '';
    } catch (RuntimeException $exception) {
        return '';
    }
}

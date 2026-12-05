<?php

require_once dirname(__DIR__) . '/include/common.php';

function HookS3_offloadAllRender_actions_add_collection_option(
    $topActions,
    array $options,
    array $collection,
    array $params
): array {
    $ref = (int) ($collection['ref'] ?? 0);
    if (!s3a_enabled() || !s3a_internal_user() || $ref <= 0 || !collection_readable($ref)) {
        return $options;
    }
    $options[] = [
        'value' => 's3_offload',
        'label' => 'Move originals to S3',
        'data_attr' => ['url' => s3a_html(s3a_url('archive', ['collection' => $ref]))],
        'category' => ACTIONGROUP_ADVANCED,
        'order_by' => 310,
    ];
    return $options;
}

function HookS3_offloadAllCron(): void
{
    if (!s3a_enabled() || PHP_SAPI !== 'cli' || ($GLOBALS['system_read_only'] ?? false)) {
        return;
    }
    try {
        require_once dirname(__DIR__) . '/include/settings.php';
        s3a_load_sdk();
        require_once dirname(__DIR__) . '/include/worker.php';
        s3a_worker();
    } catch (Throwable $exception) {
        error_log('S3 Offload worker: ' . $exception->getMessage());
    }
}

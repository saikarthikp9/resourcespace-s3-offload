<?php

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

$plugin = dirname(__DIR__) . '/s3_offload';
require $plugin . '/vendor/autoload.php';
// Exercise the worker with a minimal ResourceSpace root rather than assuming this checkout is an installation.
$fixture = sys_get_temp_dir() . '/s3-offload-archive-' . bin2hex(random_bytes(8));
mkdir($fixture . '/include', 0700, true);
mkdir($fixture . '/plugins/s3_offload/include', 0700, true);
touch($fixture . '/include/boot.php');
mkdir($fixture . '/plugins/s3_offload/hooks', 0700);
copy($plugin . '/hooks/view.php', $fixture . '/plugins/s3_offload/hooks/view.php');
copy($plugin . '/include/bootstrap.php', $fixture . '/plugins/s3_offload/include/bootstrap.php');
copy($plugin . '/include/common.php', $fixture . '/plugins/s3_offload/include/common.php');
register_shutdown_function(static function () use ($fixture): void {
    unlink($fixture . '/plugins/s3_offload/hooks/view.php');
    rmdir($fixture . '/plugins/s3_offload/hooks');
    unlink($fixture . '/plugins/s3_offload/include/common.php');
    unlink($fixture . '/plugins/s3_offload/include/bootstrap.php');
    unlink($fixture . '/include/boot.php');
    rmdir($fixture . '/plugins/s3_offload/include');
    rmdir($fixture . '/plugins/s3_offload');
    rmdir($fixture . '/plugins');
    rmdir($fixture . '/include');
    rmdir($fixture);
});
require $fixture . '/plugins/s3_offload/include/common.php';
require $plugin . '/include/storage.php';
require $plugin . '/include/worker.php';
require $fixture . '/plugins/s3_offload/hooks/view.php';
$consoleUrl = s3a_console_url(['bucket' => 'photos-bucket', 'region' => 'us-east-1', 'key' => 'photos/a & b+#.jpg']);
if ($consoleUrl !== 'https://s3.console.aws.amazon.com/s3/object/photos-bucket?region=us-east-1&prefix=photos%2Fa%20%26%20b%2B%23.jpg'
    || s3a_console_url(['bucket' => 'photos-bucket', 'key' => 'photo.jpg']) !== '') {
    throw new RuntimeException('S3 console links must encode object keys and require a region.');
}
$GLOBALS['baseurl'] = 'https://example.test';
$downloadResource = ['ref' => 42, 'file_extension' => 'jpg'];
if (s3a_download_url($downloadResource) !== 'https://example.test/pages/download.php?ref=42&size=&ext=jpg') {
    throw new RuntimeException('Ready originals must use the ResourceSpace download endpoint.');
}
$GLOBALS['terms_download'] = true;
if (!str_starts_with(s3a_download_url($downloadResource), 'https://example.test/pages/terms.php?')) {
    throw new RuntimeException('Ready originals must respect download terms.');
}
$GLOBALS['terms_download'] = false;
$GLOBALS['download_usage'] = true;
if (!str_starts_with(s3a_download_url($downloadResource), 'https://example.test/pages/download_usage.php?')) {
    throw new RuntimeException('Ready originals must respect download usage settings.');
}
$GLOBALS['download_usage'] = false;

function get_resource_data(int $ref, bool $cache = true): array
{
    return ['ref' => $ref, 'archive' => 0, 'has_image' => 1, 'file_path' => '',
        'file_extension' => 'tif', 'file_modified' => '2026-12-02 12:00:00'];
}

function get_data_by_field(int $ref, int $field, bool $single): string
{
    return 'photograph.tif';
}

function get_resource_path(int $ref, bool $path, string $size, bool $generate, string $extension): string
{
    return $GLOBALS['storagedir'] . '/' . $ref . '.' . $extension;
}

function ps_query(string $sql, array $params = []): array
{
    if (str_starts_with(ltrim($sql), 'SELECT')) {
        return str_contains($sql, 'SELECT i.* FROM s3_offload_item i') ? ($GLOBALS['test_s3_records'] ?? []) : [];
    }
    $GLOBALS['updates'][] = [$sql, $params];
    return [];
}

function require_that(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function storage_for_test(array &$objects, string $fault, bool $backup = true, string $prefix = ''): S3ArchivalStorage
{
    $handler = new MockHandler();
    $uploads = [];
    $operation = function (CommandInterface $command) use (&$objects, &$uploads, $fault): Result {
        require_that(!isset($command['ExpectedBucketOwner']), 'S3 requests must not require an account ID.');
        $bucket = $command['Bucket'];
        $method = $command->getName();
        if ($method === 'HeadBucket') {
            require_that(!isset($command['ExpectedBucketOwner']), 'The connection check must not require an account ID.');
            return new Result();
        }
        $id = $bucket . '/' . $command['Key'];
        if ($method === 'GetObjectTagging') { return new Result(['TagSet' => [['Key' => 'owner', 'Value' => 'example']]]); }
        if ($method === 'PutObjectTagging') {
            $tags = array_column($command['Tagging']['TagSet'], 'Value', 'Key');
            require_that(($tags['owner'] ?? '') === 'example' && isset($tags['resourcespace-id'], $tags['archive-request'], $tags['s3-offload-copy']), 'Offload tags must preserve other tags.');
            return new Result();
        }
        if ($method === 'CreateMultipartUpload') {
            $uploads[$id] = ['meta' => $command['Metadata'], 'parts' => []];
            return new Result(['UploadId' => 'upload-1']);
        }
        if ($method === 'UploadPart') {
            $uploads[$id]['parts'][$command['PartNumber']] = (string) $command['Body'];
            return new Result(['ETag' => '"test-part"']);
        }
        if ($method === 'CompleteMultipartUpload') {
            ksort($uploads[$id]['parts']);
            $objects[$id] = ['body' => implode('', $uploads[$id]['parts']), 'meta' => $uploads[$id]['meta']];
            unset($uploads[$id]);
            return new Result(['VersionId' => 'version-1']);
        }
        if ($method === 'PutObject') {
            if (($command['IfNoneMatch'] ?? '') === '*' && isset($objects[$id])) { throw new S3Exception('Already exists', $command, ['response' => new Response(412)]); }
            if ($fault === 'backup unavailable' && $bucket === 'backup-bucket') {
                throw new S3Exception('Denied', $command, ['response' => new Response(403)]);
            }
            $body = $command['Body'];
            if (is_resource($body)) {
                $body = stream_get_contents($body);
            } elseif (!is_string($body)) {
                $body = (string) $body;
            }
            $objects[$id] = ['body' => $body, 'meta' => $command['Metadata'] ?? []];
            return new Result(['VersionId' => 'version-1']);
        }
        if (!isset($objects[$id]) || ($fault === 'primary unavailable' && $bucket === 'primary-bucket')) {
            throw new S3Exception('Missing', $command, ['response' => new Response(404)]);
        }
        $object = $objects[$id];
        if ($method === 'HeadObject') {
            return new Result([
                'VersionId' => ($object['unversioned'] ?? false) ? 'null' : 'version-1', 'ContentLength' => strlen($object['body']), 'Metadata' => $object['meta'],
                'ObjectLockMode' => $fault === 'backup unlocked' ? '' : 'COMPLIANCE',
                'ObjectLockRetainUntilDate' => new DateTimeImmutable('+1 year'),
            ]);
        }
        if ($method === 'GetObject') {
            if ($fault === 'corrupt backup' && $bucket === 'backup-bucket') {
                return new Result(['Body' => Utils::streamFor(str_repeat('x', strlen($object['body'])))]);
            }
            if (isset($command['@http']['sink'])) {
                file_put_contents($command['@http']['sink'], $object['body']);
            }
            return new Result(['Body' => Utils::streamFor($object['body']), 'VersionId' => 'version-1']);
        }
        throw new RuntimeException('Unexpected command: ' . $method);
    };
    for ($index = 0; $index < 64; $index++) {
        $handler->append($operation);
    }
    $copies = ['primary' => ['bucket' => 'primary-bucket', 'region' => 'ap-south-1', 'prefix' => $prefix]];
    if ($backup) { $copies['backup'] = ['bucket' => 'backup-bucket', 'region' => 'ap-south-1']; }
    return new S3ArchivalStorage($copies, static fn(string $region) => new S3Client([
        'version' => 'latest', 'region' => $region,
        'credentials' => ['key' => 'testing-key', 'secret' => 'testing-secret'],
        'handler' => $handler,
    ]));
}

$storagedir = sys_get_temp_dir() . '/s3-offload-tests-' . bin2hex(random_bytes(8));
mkdir($storagedir, 0700);
$filename_field = 8;
$updates = [];

try {
    $resource = get_resource_data(42);
    $GLOBALS['s3_offload_enabled'] = true;
    $GLOBALS['test_s3_records'] = [['snapshot' => json_encode(['modified' => $resource['file_modified'], 'extension' => $resource['file_extension']])]];
    require_that(HookS3_offloadViewResourcerequest(), 'S3 offloads must suppress the unrelated offline request.');
    $GLOBALS['s3_offload_enabled'] = false;
    require_that(!HookS3_offloadViewResourcerequest(), 'Disabled plugin must not suppress offline requests.');
    $GLOBALS['s3_offload_enabled'] = true;
    $GLOBALS['test_s3_records'] = [];
    require_that(!HookS3_offloadViewResourcerequest(), 'Other offline resources must retain their request action.');
    unset($GLOBALS['test_s3_records'], $GLOBALS['s3_offload_enabled']);
    $file = $storagedir . '/42.tif';
    $alternative = $storagedir . '/42-alternative.jpg';
    $preview = $storagedir . '/42-preview.jpg';
    file_put_contents($file, 'original photograph');
    file_put_contents($alternative, 'alternative');
    file_put_contents($preview, 'preview');
    $item = ['batch' => str_repeat('a', 32), 'resource' => 42, 'state' => 'queued',
        'snapshot' => json_encode(s3a_snapshot(get_resource_data(42)), JSON_THROW_ON_ERROR)];

    foreach (['backup unavailable', 'backup unlocked', 'corrupt backup'] as $fault) {
        $objects = [];
        $failed = false;
        try {
            s3a_work_item($item, storage_for_test($objects, $fault));
        } catch (Throwable $exception) {
            $failed = true;
        }
        require_that($failed && is_file($file) && $updates === [], "Eviction must stop for $fault.");
    }

    $objects = [];
    $storage = storage_for_test($objects, '');
    $storage->testConnection();
    foreach ([403 => 'AWS denied access', 404 => 'could not find the bucket'] as $status => $expected) {
        $handler = new MockHandler();
        $handler->append(static function (CommandInterface $command) use ($status): void {
            throw new S3Exception('sensitive diagnostic', $command, ['response' => new Response($status)]);
        });
        $failing = new S3ArchivalStorage(
            ['primary' => ['bucket' => 'primary-bucket', 'region' => 'ap-south-1']],
            static fn(string $region) => new S3Client([
                'version' => 'latest', 'region' => $region,
                'credentials' => ['key' => 'testing-key', 'secret' => 'testing-secret'], 'handler' => $handler,
            ])
        );
        try {
            $failing->testConnection();
            throw new LogicException('A failed connection was accepted.');
        } catch (RuntimeException $exception) {
            require_that(str_contains($exception->getMessage(), $expected)
                && str_contains($exception->getMessage(), 'HTTP ' . $status)
                && !str_contains($exception->getMessage(), 'sensitive diagnostic'), 'Connection errors must provide safe status-specific guidance.');
        }
    }
    s3a_work_item($item, $storage);
    require_that(!is_file($file) && is_file($alternative) && is_file($preview), 'Only the verified original is evicted.');
    require_that(count($updates) === 2 && str_contains($updates[0][0], "state = 'verified'")
        && str_contains($updates[1][0], "state = 'archived'"), 'Receipt must be stored before archive finalization.');

    $manifest = json_decode($updates[0][1][1], true, flags: JSON_THROW_ON_ERROR);
    require_that(count($objects) === 2 && $manifest['resource'] === 42, 'Both buckets must contain only the original.');

    $restore = $storagedir . '/restored';
    require_that(storage_for_test($objects, 'primary unavailable')->retrieve($manifest, $restore)
        && file_get_contents($restore) === 'original photograph', 'Restore must work from the independent copy.');

    $s3_offload_stage_dir = $storagedir . '-stage';
    mkdir($s3_offload_stage_dir, 0700);
    $permanent = ['generation' => str_repeat('f', 32), 'batch' => $item['batch'], 'resource' => 42,
        'requester' => 1, 'duration_hours' => 0, 'receipt' => json_encode($manifest, JSON_THROW_ON_ERROR)];
    s3a_work_restore($permanent, storage_for_test($objects, ''));
    require_that(file_get_contents($file) === 'original photograph', 'Permanent restore must publish to the original path.');
    s3a_work_restore($permanent, storage_for_test($objects, ''));
    file_put_contents($file, 'replacement photograph');
    try {
        s3a_work_restore($permanent, storage_for_test($objects, ''));
        throw new LogicException('A replacement was overwritten.');
    } catch (S3ArchivalChanged $exception) {
        require_that(file_get_contents($file) === 'replacement photograph', 'Permanent restore must not overwrite a replacement.');
    }
    unlink($file);
    rmdir($s3_offload_stage_dir);
    $updates = [];

    unset($updates[0], $updates[1]);
    file_put_contents($file, 'changed original photograph');
    try {
        s3a_work_item($item, storage_for_test($objects, ''));
        throw new LogicException('A stale approval was accepted.');
    } catch (S3ArchivalChanged $exception) {
        require_that(file_get_contents($file) === 'changed original photograph' && $updates === [],
            'An original replaced after approval must stay local.');
    }
    $recoveryKey = 's3-offload/retry/original';
    $recoveryFile = $storagedir . '/recovery';
    file_put_contents($recoveryFile, 'recover me');
    $digest = hash_file('sha256', $recoveryFile);
    $recoveryObjects = ['primary-bucket/' . $recoveryKey => ['body' => 'recover me', 'meta' => ['sha256' => $digest], 'unversioned' => true]];
    $recovery = storage_for_test($recoveryObjects, '', false);
    $recovered = $recovery->store($recoveryKey, $recoveryFile, ['bytes' => 10, 'sha256' => $digest]);
    require_that($recovered['copies']['primary']['version'] === 'version-1', 'Matching unversioned upload must be replaced with a verified version.');
    $recoveryObjects = ['primary-bucket/' . $recoveryKey => ['body' => 'other data', 'meta' => ['sha256' => str_repeat('0', 64)], 'unversioned' => true]];
    try {
        storage_for_test($recoveryObjects, '', false)->store($recoveryKey, $recoveryFile, ['bytes' => 10, 'sha256' => $digest]);
        throw new LogicException('Mismatched object unexpectedly overwritten.');
    } catch (RuntimeException $exception) {
        require_that($recoveryObjects['primary-bucket/' . $recoveryKey]['body'] === 'other data', 'Mismatched object must remain unchanged.');
    }
    $singleObjects = [];
    $single = storage_for_test($singleObjects, '', false, 'photos/archive/');
    $singleFile = $storagedir . '/single';
    file_put_contents($singleFile, 'single copy');
    $receipt = $single->store('s3-offload/test/original', $singleFile, ['bytes' => 11, 'sha256' => hash_file('sha256', $singleFile)]);
    require_that(count($singleObjects) === 1 && $receipt['copies']['primary']['key'] === 'photos/archive/s3-offload/test/original', 'Single copy and prefix must work.');
    require_that($single->retrieve($receipt, $restore) && file_get_contents($restore) === 'single copy', 'Single copy must restore.');
    try {
        storage_for_test($singleObjects, 'primary unavailable', false)->retrieve($receipt, $restore);
        throw new LogicException('Unavailable single copy unexpectedly restored.');
    } catch (S3Exception $exception) {}
    require_once $plugin . '/include/naming.php';
    $archive = ['format' => 'date', 'date' => '2026-12-03', 'collection' => 'Wedding Photos'];
    $namedObjects = [];
    $namedStorage = storage_for_test($namedObjects, '', false);
    $namedKey = $namedStorage->chooseKey($archive, 'photo.jpg', 15, str_repeat('c', 32));
    require_that($namedKey === 's3-offload/2026/12/03/photo.jpg', 'Readable date path must match selection.');
    $namedFile = $storagedir . '/named';
    file_put_contents($namedFile, 'named photo');
    $namedManifest = ['bytes' => 11, 'sha256' => hash_file('sha256', $namedFile), 'batch' => str_repeat('c', 32), 'resource' => 15, 'path_format' => 'date'];
    $namedReceipt = $namedStorage->store($namedKey, $namedFile, $namedManifest);
    require_that($namedStorage->retrieve($namedReceipt, $restore) && file_get_contents($restore) === 'named photo', 'Named archive must restore.');
    $collision = $namedStorage->chooseKey($archive, 'photo.jpg', 16, str_repeat('d', 32));
    require_that($collision === 's3-offload/2026/12/03/photo--16.jpg', 'Collision must use a distinct path.');
    $namedStorage->store($namedKey, $namedFile, $namedManifest);
    try {
        $conflictingManifest = $namedManifest; $conflictingManifest['batch'] = str_repeat('d', 32);
        $namedStorage->store($namedKey, $namedFile, $conflictingManifest);
        throw new LogicException('Unrelated archive key was reused.');
    } catch (RuntimeException $e) { require_that($e->getMessage() === 'The selected offload path is already in use.', 'A collision must never overwrite an unrelated object.'); }
    require_that(count($namedObjects) === 1, 'Retry must reuse the original path.');
    require_that(s3a_path_candidate(['format' => 'collection_date_id', 'date' => '2026-12-03', 'collection' => 'Wedding Photos'], 'photo.jpg', 15, str_repeat('c', 32), 0) === 's3-offload/Wedding-Photos/2026-12-03/photo--15.jpg', 'Collection paths must be readable.');
    $namedWorkerFile = $storagedir . '/44.tif';
    file_put_contents($namedWorkerFile, 'worker original');
    $namedSnapshot = s3a_snapshot(get_resource_data(44));
    $namedSnapshot['_archive'] = $archive;
    $namedItem = ['batch' => str_repeat('e', 32), 'resource' => 44, 'state' => 'queued', 'snapshot' => json_encode($namedSnapshot, JSON_THROW_ON_ERROR)];
    $workerObjects = []; $updates = [];
    s3a_work_item($namedItem, storage_for_test($workerObjects, '', false));
    require_that(!is_file($namedWorkerFile) && count($updates) === 3 && str_contains($updates[0][0], 'SET snapshot'), 'Worker must persist its chosen path before archiving.');
    $savedSnapshot = json_decode($updates[0][1][1], true, flags: JSON_THROW_ON_ERROR);
    require_that(($savedSnapshot['_archive']['key'] ?? '') === 's3-offload/2026/12/03/photograph.tif', 'Worker must save the readable path for retries.');
    $updates = [];
    $largeFile = $storagedir . '/43.tif';
    $stream = fopen($largeFile, 'wb');
    ftruncate($stream, 17 * 1024 * 1024);
    fclose($stream);
    $largeItem = ['batch' => str_repeat('b', 32), 'resource' => 43, 'state' => 'queued',
        'snapshot' => json_encode(s3a_snapshot(get_resource_data(43)), JSON_THROW_ON_ERROR)];
    $objects = [];
    s3a_work_item($largeItem, storage_for_test($objects, ''));
    require_that(!is_file($largeFile) && count($objects) === 2, 'A multipart original must be verifiable in both buckets.');
    try {
        S3ArchivalStorage::validateDestinations([
            'primary' => ['bucket' => 'archive-bucket', 'region' => 'ap-south-1'],
            'backup' => ['bucket' => 'archive-bucket', 'region' => 'ap-south-1'],
        ]);
        throw new LogicException('Using one bucket for both copies was accepted.');
    } catch (DomainException $exception) {
        require_that($exception->getMessage() === 'Choose two different S3 buckets.', 'Two distinct buckets are required.');
    }
    echo "Passed archive safety, same-account copies, connection checks, backup restore, changed originals, and multipart uploads.\n";
} finally {
    foreach (glob($storagedir . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($storagedir);
}

<?php

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Aws\S3\MultipartUploader;

final class S3ArchivalStorage
{
    private array $copies;

    public function __construct(array $copies, private $clientFactory = null,
        #[\SensitiveParameter] private array $credentials = [])
    {
        self::validateDestinations($copies);
        $this->copies = $copies;
    }

    public static function validateDestinations(array $copies): void
    {
        if (!isset($copies['primary'])) {
            throw new DomainException('Enter the primary S3 bucket.');
        }
        foreach ($copies as $name => $copy) {
            if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', (string) ($copy['bucket'] ?? ''))
                || !preg_match('/^[a-z]{2}(?:-[a-z0-9]+)+-[0-9]+$/D', (string) ($copy['region'] ?? ''))) {
                throw new DomainException('Enter a valid bucket name and region for each enabled destination.');
            }
        }
        if (isset($copies['backup']) && $copies['primary']['bucket'] === $copies['backup']['bucket']) {
            throw new DomainException('Choose two different S3 buckets.');
        }
    }

    private function client(string $region): S3Client
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)($region);
        }
        $options = ['version' => 'latest', 'region' => $region, 'http' => ['connect_timeout' => 5]];
        if ($this->credentials !== []) {
            $options['credentials'] = $this->credentials;
        }
        return new S3Client($options);
    }

    public function testConnection(): void
    {
        foreach ($this->copies as $role => $copy) {
            try {
                $this->client($copy['region'])->headBucket([
                    'Bucket' => $copy['bucket'],
                    '@http' => ['timeout' => 8],
                ]);
            } catch (S3Exception $exception) {
                $status = $exception->getStatusCode();
                $hint = match ($status) {
                    301, 307, 400 => 'Check the bucket name and region, and verify the credentials and server clock.',
                    403 => 'AWS denied access or could not authenticate the request. Check the credentials, session token, and s3:ListBucket permission and bucket policy.',
                    404 => 'AWS could not find the bucket. Check its name and region.',
                    default => 'Check server network access, credentials, bucket region, and IAM access.',
                };
                $detail = $status === null ? '' : ' (HTTP ' . (int) $status . ')';
                throw new RuntimeException(ucfirst($role) . ' bucket connection failed' . $detail . '. ' . $hint, 0, $exception);
            } catch (\Throwable $exception) {
                throw new RuntimeException(ucfirst($role) . ' bucket connection failed. Check server network access and the AWS credentials configuration.', 0, $exception);
            }
        }
    }

    public function chooseKey(array $archive, string $filename, int $ref, string $batch): string
    {
        require_once __DIR__ . '/naming.php';
        for ($attempt = 0; $attempt < 1000; $attempt++) {
            $key = s3a_path_candidate($archive, $filename, $ref, $batch, $attempt);
            $available = true;
            foreach ($this->copies as $copy) {
                $prefix = trim((string) ($copy['prefix'] ?? ''), '/');
                $actual = ($prefix === '' ? '' : $prefix . '/') . $key;
                foreach ([$actual] as $candidate) {
                    try {
                        $this->client($copy['region'])->headObject(['Bucket' => $copy['bucket'], 'Key' => $candidate]);
                        $available = false;
                        break;
                    } catch (S3Exception $e) {
                        if ($e->getStatusCode() !== 404) { throw $e; }
                    }
                }
                if (!$available) { break; }
            }
            if ($available) { return $key; }
        }
        throw new RuntimeException('Could not find an available offload filename.');
    }

    public function store(string $key, string $file, array $manifest): array
    {
        $result = [];
        foreach ($this->copies as $name => $copy) {
            $objectKey = trim((string) ($copy['prefix'] ?? ''), '/');
            $objectKey = ($objectKey === '' ? '' : $objectKey . '/') . $key;
            $args = ['Bucket' => $copy['bucket'], 'Key' => $objectKey];
            $client = $this->client($copy['region']);
            $named = isset($manifest['path_format']);
            $upload = false;
            try {
                $head = $client->headObject($args);
                if ($named && ($head['Metadata']['archive-request'] ?? '') !== $manifest['batch']) {
                    throw new RuntimeException('The selected offload path is already in use.');
                }
                if (($head['VersionId'] ?? '') === '' || ($head['VersionId'] ?? '') === 'null') {
                    if ((int) $head['ContentLength'] !== $manifest['bytes']
                        || ($head['Metadata']['sha256'] ?? '') !== $manifest['sha256']) {
                        throw new RuntimeException('An existing unversioned object does not match the approved original.');
                    }
                    $upload = true;
                }
            } catch (S3Exception $exception) {
                if ($exception->getStatusCode() !== 404) {
                    throw $exception;
                }
                $upload = true;
            }
            if ($upload) {
                $stream = fopen($file, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Unable to read the original.');
                }
                try {
                    $params = $args + [
                        'Metadata' => ['sha256' => $manifest['sha256']] + ($named ? ['archive-request' => $manifest['batch']] : []),
                        'StorageClass' => 'STANDARD',
                    ];
                    if ($manifest['bytes'] < 16 * 1024 * 1024) {
                        $client->putObject($params + [
                            'Body' => $stream,
                            'IfNoneMatch' => $named ? '*' : null,
                            'ChecksumSHA256' => base64_encode(hex2bin($manifest['sha256'])),
                        ]);
                    } else {
                        (new MultipartUploader($client, $stream, [
                            'bucket' => $copy['bucket'],
                            'key' => $objectKey,
                            'params' => $params,
                            'concurrency' => 1,
                            'before_complete' => $named ? static function ($command) { $command['IfNoneMatch'] = '*'; } : null,
                        ]))->upload();
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $head = $client->headObject($args);
            }

            $version = $head['VersionId'] ?? '';
            if ($version === '' || $version === 'null' || (int) $head['ContentLength'] !== $manifest['bytes']
                || ($head['Metadata']['sha256'] ?? '') !== $manifest['sha256']) {
                throw new RuntimeException('An S3 copy is unversioned or does not match the approved original.');
            }
            if ($name === 'backup' && (!in_array($head['ObjectLockMode'] ?? '', ['GOVERNANCE', 'COMPLIANCE'], true)
                || !isset($head['ObjectLockRetainUntilDate'])
                || $head['ObjectLockRetainUntilDate']->getTimestamp() <= time())) {
                throw new RuntimeException('The backup object must have active S3 Object Lock retention.');
            }
            $body = $client->getObject($args + ['VersionId' => $version, '@http' => ['stream' => true]])['Body'];
            $hash = hash_init('sha256');
            $bytes = 0;
            try {
                while (!$body->eof()) {
                    $chunk = $body->read(1024 * 1024);
                    if ($chunk === '' && !$body->eof()) {
                        throw new RuntimeException('S3 returned an incomplete stream.');
                    }
                    $bytes += strlen($chunk);
                    hash_update($hash, $chunk);
                }
            } finally {
                $body->close();
            }
            if ($bytes !== $manifest['bytes'] || hash_final($hash) !== $manifest['sha256']) {
                throw new RuntimeException('An S3 copy failed checksum verification.');
            }
            if (isset($manifest['resource'], $manifest['batch'])) {
                $tagArgs = ['Bucket' => $copy['bucket'], 'Key' => $objectKey, 'VersionId' => $version];
                $existingTags = $client->getObjectTagging($tagArgs)['TagSet'] ?? [];
                $tags = [];
                foreach ($existingTags as $tag) { $tags[$tag['Key']] = $tag['Value']; }
                $tags['resourcespace-id'] = (string) $manifest['resource'];
                $tags['archive-request'] = $manifest['batch'];
                $tags['s3-offload-copy'] = (string) $name;
                if (count($tags) > 10) { throw new RuntimeException('S3 object has no room for offload tags.'); }
                $tagSet = [];
                foreach ($tags as $tagKey => $value) { $tagSet[] = ['Key' => $tagKey, 'Value' => $value]; }
                $client->putObjectTagging($tagArgs + ['Tagging' => ['TagSet' => $tagSet]]);
            }
            $result[$name] = [
                'bucket' => $copy['bucket'], 'region' => $copy['region'],
                'key' => $objectKey, 'version' => $version,
            ];
        }
        $manifest['copies'] = $result;
        return $manifest;
    }

    public function retrieve(array $receipt, string $path): bool
    {
        try {
            return $this->retrieveCopy($receipt['copies']['primary'], $receipt, $path);
        } catch (S3Exception | RuntimeException $exception) {
            if (is_file($path)) {
                unlink($path);
            }
            if (!isset($receipt['copies']['backup'])) {
                throw $exception;
            }
            return $this->retrieveCopy($receipt['copies']['backup'], $receipt, $path);
        }
    }

    private function retrieveCopy(array $copy, array $receipt, string $path): bool
    {
        $client = $this->client($copy['region']);
        $args = [
            'Bucket' => $copy['bucket'],
            'Key' => $copy['key'],
            'VersionId' => $copy['version'],
        ];
        $head = $client->headObject($args);
        $cold = in_array($head['StorageClass'] ?? '', ['GLACIER', 'DEEP_ARCHIVE'], true);
        if ($cold && !str_contains($head['Restore'] ?? '', 'ongoing-request="false"')) {
            if (!str_contains($head['Restore'] ?? '', 'ongoing-request="true"')) {
                try {
                    $client->restoreObject($args + [
                        'RestoreRequest' => ['Days' => 2, 'GlacierJobParameters' => ['Tier' => 'Standard']],
                    ]);
                } catch (S3Exception $exception) {
                    if ($exception->getAwsErrorCode() !== 'RestoreAlreadyInProgress') {
                        throw $exception;
                    }
                }
            }
            return false;
        }
        $client->getObject($args + ['SaveAs' => $path]);
        if ((s3a_file_identity($path)['size'] ?? null) !== $receipt['bytes']
            || hash_file('sha256', $path) !== $receipt['sha256']) {
            throw new RuntimeException('The restored file failed checksum verification.');
        }
        return true;
    }
}

<?php

namespace ByJG\AnyDataset\NoSql;

use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use ByJG\AnyDataset\Core\AnyDataset;
use ByJG\AnyDataset\Core\GenericIterator;
use ByJG\Util\Uri;
use Override;
use RuntimeException;

class AwsS3Driver implements KeyValueInterface, RegistrableInterface
{
    use AwsCredentialsTrait;

    const PARAM_BUCKET_ENDPOINT = 'bucket_endpoint';
    const PARAM_USE_ARN_REGION = 'use_arn_region';
    const PARAM_USE_ACCELERATE_ENDPOINT = 'use_accelerate_endpoint';
    const PARAM_USE_PATH_STYLE_ENDPOINT = 'use_path_style_endpoint';
    const PARAM_DISABLE_MULTIREGION_ACCESS_POINTS = 'disable_multiregion_access_points';

    /**
     * DeleteObjects accepts at most 1000 keys per call.
     */
    protected const BATCH_SIZE = 1000;

    /**
     * @var S3Client
     */
    protected S3Client $s3Client;

    /**
     * @var string
     */
    protected string $bucket;

    /**
     * AwsS3Driver constructor.
     *
     *  s3://key:secret@region/bucket
     *
     * @param string $connectionString
     */
    public function __construct(string $connectionString)
    {
        $uri = new Uri($connectionString);

        $defaultParameters =
            [
                'version'     => 'latest',
                'region'      => $uri->getHost(),
            ] + self::credentialsFromUri($uri);

        $extraParameters = [];
        parse_str($uri->getQuery(), $extraParameters);

        $createBucket = false;
        if (isset($extraParameters["create"])) {
            $createBucket = ($extraParameters["create"] == "true");
            unset($extraParameters["create"]);
        }

        $s3Parameters = [];
        foreach (array_merge($defaultParameters, $extraParameters) as $key => $value) {
            if (is_string($value)) {
                if (strtolower($value) === "true") {
                    $value = true;
                } elseif (strtolower($value) === "false") {
                    $value = false;
                } elseif (is_numeric($value)) {
                    $value = (int)$value;
                }
            }
            $s3Parameters[$key] = $value;
        }

        $this->s3Client = new S3Client($s3Parameters);

        $this->bucket = preg_replace('~^/~', '', $uri->getPath()) ?? '';

        try {
            $this->s3Client->headBucket([
                'Bucket' => $this->bucket,
            ]);
        } catch (S3Exception $ex) {
            if (str_contains($ex->getMessage(), "404") && $createBucket) {
                $this->s3Client->createBucket([
                    'ACL' => 'private',
                    'Bucket' => $this->bucket,
                    'CreateBucketConfiguration' => [
                        'LocationConstraint' => $uri->getHost(),
                    ],
                ]);
            } else {
                throw $ex;
            }
        }
    }

    /**
     * @param array $options
     * @return GenericIterator
     */
    #[Override]
    public function getIterator(array $options = []): GenericIterator
    {
        $data = array_merge(
            [
                'Bucket' => $this->bucket,
            ],
            $options
        );

        $result = $this->s3Client->listObjects($data);

        $contents = [];
        if (isset($result['Contents'])) {
            $contents = $result['Contents'];
        }
        return (new AnyDataset($contents))->getIterator();
    }

    #[Override]
    public function get(string|int|object $key, array $options = []): mixed
    {
        $data = array_merge(
            [
                'Bucket' => $this->bucket,
                'Key'    => $key
            ],
            $options
        );

        $result = $this->s3Client->getObject($data);

        return $result["Body"]?->getContents() ?? '';
    }

    #[Override]
    public function put(string|int|object $key, mixed $value, array $options = []): Result
    {
        $data = array_merge(
            [
                'Bucket' => $this->bucket,
                'Key'    => $key,
                'Body'   => $value,
            ],
            $options
        );

//        if (!empty($contentType)) {
//            $data['ContentType'] = $contentType;
//        }

        if (!isset($data['ACL'])) {
            $data['ACL'] = 'private';
        }

        return $this->s3Client->putObject($data);
    }

    #[Override]
    public function remove(string|int|object $key, array $options = []): bool
    {
        $data = array_merge(
            [
                'Bucket' => $this->bucket,
                'Key'    => $key
            ],
            $options
        );

        $this->s3Client->deleteObject($data);
        return true;
    }

    #[Override]
    public function getDbConnection(): S3Client
    {
        return $this->s3Client;
    }

    #[Override]
    public function getChunk(string|int|object $key, array $options = [], int $size = 1024, int $offset = 0): mixed
    {
        $part = ($offset * $size);

        $untilByte = ($part + $size - 1);

        $options = array_merge(
            $options,
            [
                'Range' => "bytes=$part-$untilByte"
            ]
        );

        return $this->get($key, $options);
    }

    /**
     * Puts the documents one by one with put(): S3 has no batch put.
     *
     * @param KeyValueDocument[] $keyValueArray
     * @param array $options The same options as put()
     * @return Result[] The PutObject results
     */
    #[Override]
    public function putBatch(array $keyValueArray, array $options = []): array
    {
        $results = [];
        foreach ($keyValueArray as $document) {
            $results[] = $this->put($document->getKey(), $document->getValue(), $options);
        }
        return $results;
    }

    /**
     * Removes the keys with DeleteObjects, 1000 per request.
     *
     * @param array<string|int|object> $keys
     * @param array $options Extra DeleteObjects parameters
     * @return Result[] The DeleteObjects results
     * @throws RuntimeException When S3 could not delete some of the keys
     */
    #[Override]
    public function removeBatch(array $keys, array $options = []): array
    {
        $results = [];
        foreach (array_chunk($keys, static::BATCH_SIZE) as $chunk) {
            $data = array_merge(
                [
                    'Bucket' => $this->bucket,
                    'Delete' => [
                        'Objects' => array_map(fn($key) => ['Key' => $key], $chunk),
                    ],
                ],
                $options
            );

            $result = $this->s3Client->deleteObjects($data);
            $results[] = $result;

            if (!empty($result['Errors'])) {
                $failed = array_map(
                    fn(array $error) => ($error['Key'] ?? '') . ' (' . ($error['Code'] ?? '') . ': ' . ($error['Message'] ?? '') . ')',
                    $result['Errors']
                );
                throw new RuntimeException("S3 could not delete the key(s): " . implode(', ', $failed));
            }
        }
        return $results;
    }

    public function client(): S3Client
    {
        return $this->s3Client;
    }

    #[Override]
    public static function schema(): array
    {
        return ["s3"];
    }

    #[Override]
    public function rename(string|int|object $oldKey, string|int|object $newKey): void
    {
        /** @psalm-suppress InvalidCast */
        $oldKeyStr = is_object($oldKey) ? (string)$oldKey : $oldKey;

        $data = [
            'Bucket' => $this->bucket,
            'Key'    => $newKey,
            'CopySource' => "{$this->bucket}/{$oldKeyStr}",
        ];

        $this->s3Client->copyObject($data);
        $this->remove($oldKey);
    }

    #[Override]
    public function has(string|int|object $key, $options = []): bool
    {
        return $this->s3Client->doesObjectExistV2($this->bucket, $key, false, $options);
    }
}

---
sidebar_position: 3
title: AWS S3
description: AWS S3 and S3-compatible storage as a Key/Value store
---

# AWS S3

Amazon S3 (Simple Storage Service) is an object storage service that offers industry-leading scalability, data
availability, security, and performance. This driver allows you to interact with S3 and S3-compatible storage services (
like MinIO, Ceph) through a KeyValue interface.

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://access_key:secret_key@region/bucket');
```

The full connection string format:

```text
s3://access_key:secret_key@region/bucket?option1=value1&option2=value2
```

Example:

```text
s3://AKA12345678899:aaaaaaaaaaaaaaaaaaaaaaaaa@us-east-1/mybucket
```

## Credentials

The `access_key:secret_key@` part is optional:

| Connection string | Credentials used |
|---|---|
| `s3://access_key:secret_key@region/bucket` | The static key and secret from the URI |
| `s3://access_key@region/bucket` | The static key with an empty secret |
| `s3://region/bucket` | The AWS SDK [default credential provider chain](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials_default_chain.html): environment variables (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`), the `~/.aws` files, then the ECS/EC2 instance role |

Leave the credentials out of the URI to use an IAM role or the environment.

## Connection Options

You can add any additional parameters supported by the S3 API to the query string. For a comprehensive list, refer to:
- [AWS SDK for PHP Client Configuration](https://docs.aws.amazon.com/aws-sdk-php/v3/api/class-Aws.AwsClient.html#___construct)
- [S3 Client Configuration](https://docs.aws.amazon.com/aws-sdk-php/v3/api/class-Aws.S3.S3Client.html#___construct)

### Custom Endpoint

One common parameter is `endpoint`, which allows you to set a custom endpoint for working with S3-compatible services like MinIO, Ceph, or a local test environment:

```text
s3://access_key:secret_key@us-east-1/mybucket?endpoint=http://localhost:9000
```

### Bucket Creation

:::tip Auto-create Bucket
The library provides a special parameter `create` that will automatically create the bucket if it doesn't exist:

```text
s3://access_key:secret_key@us-east-1/mybucket?create=true
```

:::

You can combine multiple parameters:

```text
s3://access_key:secret_key@us-east-1/mybucket?create=true&endpoint=http://localhost:9000
```

## Basic Operations

### List all objects

List all objects in the bucket:

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');
$iterator = $s3->getIterator();
print_r($iterator->toArray());
```

You can filter objects by prefix and set other options:

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');
$iterator = $s3->getIterator([
    'Prefix' => 'folder/', // List objects with this prefix
    'MaxKeys' => 100       // Maximum number of keys to retrieve
]);
print_r($iterator->toArray());
```

### Inserting/Updating data

Store an object with a specific key:

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');
$s3->put("object_name", "value");
```

You can also specify additional options:

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');
$s3->put(
    "object_name", 
    "value",
    [
        'ContentType' => 'text/plain',
        'ACL' => 'public-read'
    ]
);
```

### Checking if a key exists

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');
if ($s3->has("object_name")) {
    echo "Object exists!";
}
```

### Retrieving a value

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');
$value = $s3->get("object_name");
```

With options:

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');
$value = $s3->get("object_name", [
    'ResponseContentType' => 'application/json'
]);
```

### Retrieving portions of a large object

For large objects, you can retrieve specific chunks to manage memory usage:

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');

// The offset is the chunk number, not a byte position: bytes (offset * size) to (offset * size + size - 1)
// Get the first 1024 bytes (bytes 0-1023)
$chunk1 = $s3->getChunk("object_name", [], 1024, 0);
// Get the next 1024 bytes (bytes 1024-2047)
$chunk2 = $s3->getChunk("object_name", [], 1024, 1);

// Example of reading a large file in chunks
$size = 1024;
$offset = 0;
$data = "";
do {
    $chunk = $s3->getChunk("object_name", [], $size, $offset);
    $data .= $chunk;
    $offset++;
} while (strlen($chunk) == $size);
```

### Removing a value

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');
$s3->remove("object_name");
```

### Renaming a key

```php
<?php
$s3 = \ByJG\AnyDataset\NoSql\Factory::getInstance('s3://....');
$s3->rename("old_key_name", "new_key_name");
```

### Batch operations

`putBatch()` stores several objects and `removeBatch()` removes several keys.

```php
<?php
use ByJG\AnyDataset\NoSql\Factory;
use ByJG\AnyDataset\NoSql\KeyValueDocument;

$s3 = Factory::getInstance('s3://....');

$s3->putBatch([
    new KeyValueDocument("object_1", "value 1"),
    new KeyValueDocument("object_2", "value 2"),
]);

$s3->removeBatch(["object_1", "object_2"]);
```

- S3 has no batch put: `putBatch()` calls `put()` for each document, one after the other, with the same options.
  It returns the `Aws\Result` of each `PutObject` call.
- `removeBatch()` uses [DeleteObjects](https://docs.aws.amazon.com/AmazonS3/latest/API/API_DeleteObjects.html),
  1000 keys per request (the S3 limit). The options are added to each `DeleteObjects` request.
  It returns the `Aws\Result` of each call.
- If S3 could not delete some keys, `removeBatch()` throws a `RuntimeException` listing them with the S3 error code.
  The keys of the requests sent before, and the other keys of the same request, were deleted.
- A batch is not a transaction.

## Further Reading

- [AWS SDK for PHP - S3 Documentation](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/s3-examples.html)
- [S3 Client API Reference](https://docs.aws.amazon.com/aws-sdk-php/v3/api/class-Aws.S3.S3Client.html)

----
[Open source ByJG](http://opensource.byjg.com)
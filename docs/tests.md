---
sidebar_position: 5
title: Running Tests
description: How to run the test suite for AnyDataset NoSQL
---

# Running Tests

This library includes comprehensive tests for all supported drivers. You can run the tests using Docker for local
testing or configure connections to actual cloud services.

## Using Docker for Local Testing

A Docker Compose configuration is provided to set up local testing environments:

```bash
# Start the test infrastructure (MongoDB, RustFS for S3, DynamoDB Local)
docker compose up -d

# Run the tests
vendor/bin/phpunit
```

`phpunit.xml` already sets the connection strings of the Docker Compose services. Export a variable to use
another server; an exported value takes precedence over the one in `phpunit.xml`:

```bash
export MONGODB_CONNECTION="mongodb://rootuser:rootpass@127.0.0.1/test"
export S3_CONNECTION="s3://aaa:12345678@us-east-1/mybucket?create=true&endpoint=http://127.0.0.1:9000"
export DYNAMODB_CONNECTION="dynamodb://accesskey:secretkey@us-east-1/tablename?endpoint=http://127.0.0.1:8000"
```

## Environment Variables

The following environment variables can be configured to customize the test connections:

| Variable                | Description                         | Example                                                |
|-------------------------|-------------------------------------|--------------------------------------------------------|
| MONGODB_CONNECTION      | Connection string for MongoDB       | mongodb://rootuser:rootpass@127.0.0.1/test             |
| S3_CONNECTION           | Connection string for S3            | s3://accesskey:secretkey@region/bucketname?create=true |
| DYNAMODB_CONNECTION     | Connection string for DynamoDB      | dynamodb://accesskey:secretkey@region/tablename        |

There are no tests for the Cloudflare KV driver.

## Running Specific Test Suites

To run tests for a specific driver only, pass its test file:

```bash
# Run only MongoDB tests
vendor/bin/phpunit tests/MongoDbDriverTest.php

# Run only S3 tests
vendor/bin/phpunit tests/AwsS3DriverTest.php

# Run only DynamoDB tests
vendor/bin/phpunit tests/AwsDynamoDbDriverTest.php tests/DynamoDbAttributeTypeTest.php
```

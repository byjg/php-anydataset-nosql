---
sidebar_position: 2
title: AWS DynamoDB
description: AWS DynamoDB Key/Value driver with type-safe attribute definitions
---

# AWS DynamoDB

AWS DynamoDB is a managed NoSQL database service that provides fast and predictable performance with seamless
scalability. This driver provides a Key/Value interface for DynamoDB.

```php
<?php
$dynamodb = \ByJG\AnyDataset\NoSql\Factory::getInstance('dynamodb://access_key:secret_key@region/tablename');
```

The full connection string format:

```
dynamodb://access_key:secret_key@region/tablename?option1=value1&option2=value2
```

Example:

```
dynamodb://AKA12345678899:aaaaaaaaaaaaaaaaaaaaaaaaa@us-east-1/mytable
```

## Credentials

The `access_key:secret_key@` part is optional:

| Connection string | Credentials used |
|---|---|
| `dynamodb://access_key:secret_key@region/tablename` | The static key and secret from the URI |
| `dynamodb://access_key@region/tablename` | The static key with an empty secret |
| `dynamodb://region/tablename` | The AWS SDK [default credential provider chain](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials_default_chain.html): environment variables (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`), the `~/.aws` files, then the ECS/EC2 instance role |

Leave the credentials out of the URI to use an IAM role or the environment.

## Connection Options

You can add any extra arguments supported by the DynamoDB API to the query string. For a comprehensive list, refer to
the [AWS SDK for PHP Client Configuration](https://docs.aws.amazon.com/aws-sdk-php/v3/api/class-Aws.AwsClient.html#___construct).

### Custom Endpoint

One of the most common parameters is `endpoint`, which allows you to set a custom endpoint for DynamoDB Local (for
development/testing):

```text
dynamodb://access_key:secret_key@us-east-1/tablename?endpoint=http://localhost:8000
```

## DynamoDB Data Structure

DynamoDB stores information using a specific attribute format that differs from typical object structures.

For example, a DynamoDB native representation looks like this:

```php
[
    'id'      => ['N' => '1201'],
    'time'    => ['N' => $time],
    'error'   => ['S' => 'Executive overflow'],
    'message' => ['S' => 'no vacant areas']
]
```

:::tip Simplified Format
This library abstracts the DynamoDB format to let you use a more familiar representation:

```php
[
    'id'      => 1201,
    'time'    => $time,
    'error'   => 'Executive overflow',
    'message' => 'no vacant areas'
]
```

:::

## Type Definitions

When using the put/get/remove methods, you need to provide type information through the `options` parameter to define the data model.

This library provides a `DynamoDbAttributeType` enum for defining attribute types, making your code more maintainable and less error-prone:

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;

// Example of options using the enum
$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::Number,
        "time" => DynamoDbAttributeType::Number,
        "error" => DynamoDbAttributeType::String,
        "message" => DynamoDbAttributeType::String
    ]
];
```

### Key Attribute Type Matching

:::warning Important
The attribute type you define for your primary key in the `options` array **MUST** match the attribute type defined in
your DynamoDB table schema. Mismatching these types will result in a `ValidationException: Type mismatch for key` error.
:::

For example, if your DynamoDB table defines the `id` attribute as type `NUMBER` (`N`), you must use:

```php
$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::Number, // This must match the table schema
        // other attributes...
    ]
];
```

Similarly, if your table defines the key as `STRING` (`S`), you must use `DynamoDbAttributeType::String`.

### Available Attribute Types

The `DynamoDbAttributeType` enum provides the following types:

| Enum Case  | Value  | Description                            |
|------------|--------|----------------------------------------|
| Number     | 'N'    | Represents a number                    |
| String     | 'S'    | Represents a string                    |
| Binary     | 'B'    | Represents binary data                 |
| Boolean    | 'BOOL' | Represents a boolean value             |
| Null       | 'NULL' | Represents a null value                |
| Map        | 'M'    | Represents a map (nested attributes)   |
| List       | 'L'    | Represents a list (ordered collection) |
| StringSet  | 'SS'   | Represents a set of strings            |
| NumberSet  | 'NS'   | Represents a set of numbers            |
| BinarySet  | 'BS'   | Represents a set of binary values      |

## Basic Operations

### Inserting/Updating data

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$dynamodb = Factory::getInstance('dynamodb://....');

// Define types using the enum
$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::Number,
        "time" => DynamoDbAttributeType::Number,
        "error" => DynamoDbAttributeType::String,
        "message" => DynamoDbAttributeType::String
    ]
];

$dynamodb->put(
    1201,  // Primary key value
    [
        "time" => 1234567899,
        "error" => 'Executive overflow',
        "message" => "No Vacant Areas"
    ],
    $options  // Type definitions
);
```

:::note
The key value (1201) is passed as the first parameter to the `put` method. You don't need to include this value in the
data array as the library will automatically add it for you.
:::

### Retrieving a value

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$dynamodb = Factory::getInstance('dynamodb://....');

$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::Number,
    ]
];

$value = $dynamodb->get(1201, $options);

/* Returns:
[
    'id'      => 1201,
    'time'    => 1234567899,
    'error'   => 'Executive overflow',
    'message' => 'No Vacant Areas'
]
*/
```

### Checking if a key exists

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$dynamodb = Factory::getInstance('dynamodb://....');

$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::Number,
    ]
];

if ($dynamodb->has(1201, $options)) {
    echo "Key exists!";
}
```

### Removing a value

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$dynamodb = Factory::getInstance('dynamodb://....');

$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::Number,
    ]
];

$dynamodb->remove(1201, $options);
```

### Batch operations

`putBatch()` writes several items and `removeBatch()` removes several keys with
[BatchWriteItem](https://docs.aws.amazon.com/amazondynamodb/latest/APIReference/API_BatchWriteItem.html).
They take the same options as `put()` and `remove()`.

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;
use ByJG\AnyDataset\NoSql\KeyValueDocument;

$dynamodb = Factory::getInstance('dynamodb://....');

$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::Number,
        "message" => DynamoDbAttributeType::String
    ]
];

$dynamodb->putBatch(
    [
        new KeyValueDocument(1201, ["message" => "No Vacant Areas"]),
        new KeyValueDocument(1202, ["message" => "Executive overflow"]),
    ],
    $options
);

$dynamodb->removeBatch([1201, 1202], $options);
```

- DynamoDB accepts up to 25 requests per call: longer lists are sent in chunks of 25.
- The items DynamoDB returns as `UnprocessedItems` are sent again, waiting a little longer each time, up to
  5 times. If some are still unprocessed, a `RuntimeException` is thrown; the chunks sent before were written.
- Both methods return the `Aws\Result` of each `BatchWriteItem` call.
- A batch is not a transaction, and the same key cannot appear twice in one chunk (DynamoDB rejects the request).

## Querying Data

To get a list of objects, you need to use either `KeyConditions` (for queries on the primary key) or `ScanFilter` (for scanning the entire table) in the options array.

The options are sent to DynamoDB as they are (`Query` or `Scan` request). `getIterator()` does not use `Types`:
each value is decoded from the type DynamoDB returns with it.

### Query using KeyConditions

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$dynamodb = Factory::getInstance('dynamodb://....');

$options = [
   "TableName" => "mytable", // Optional: the table of the connection string by default
   "KeyConditions" => [
       "id" => [
           "AttributeValueList" => [
               [DynamoDbAttributeType::Number->value => "1201"]
           ],
           "ComparisonOperator" => "EQ"
       ]
   ]
];

$iterator = $dynamodb->getIterator($options);
print_r($iterator->toArray());
```

:::info
When using the query operation, the key must match the key used in the table schema, and the type must also match.
:::

### Scan using ScanFilter

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$dynamodb = Factory::getInstance('dynamodb://....');

$options = [
   "TableName" => "mytable", // Optional: the table of the connection string by default
   "ScanFilter" => [
       "error" => [
           "AttributeValueList" => [
               [DynamoDbAttributeType::String->value => "Executive overflow"]
           ],
           "ComparisonOperator" => "EQ"
       ]
   ]
];

$iterator = $dynamodb->getIterator($options);
print_r($iterator->toArray());
```

:::caution Performance
The Scan operation searches through the entire table, which can be slower but allows you to filter on non-key
attributes. For production use with large tables, prefer Query operations when possible.
:::

:::tip Large results
The iterator requests the pages from DynamoDB while the rows are read: only the current page is in memory. Walk it
with `foreach` to read a large result; `toArray()` loads all the rows. The iterator moves forward only: to read the
rows again, call `getIterator()` again.

```php
foreach ($dynamodb->getIterator($options) as $row) {
    echo $row->get("message") . "\n";
}
```
:::

## Working with Complex Data Types

:::tip Automatic Type Conversion
The AWS DynamoDB driver handles complex data types automatically. You just need to specify the correct type in the
options and pass the data in normal PHP format.
:::

### Boolean Values

Boolean values should be actual PHP booleans:

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::String,
        "isActive" => DynamoDbAttributeType::Boolean
    ]
];

$dynamodb = Factory::getInstance('dynamodb://....');
$dynamodb->put(
    'user123',
    [
        "isActive" => true  // Use actual boolean, not string
    ],
    $options
);
```

### Lists

For LIST types, you can use a regular PHP array:

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::String,
        "items" => DynamoDbAttributeType::List
    ]
];

$dynamodb = Factory::getInstance('dynamodb://....');
$dynamodb->put(
    'order123',
    [
        "items" => ["item1", "item2", "item3"]  // Regular PHP array
    ],
    $options
);
```

### Maps

MAP types can also use a regular PHP associative array:

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::String,
        "details" => DynamoDbAttributeType::Map
    ]
];

$dynamodb = Factory::getInstance('dynamodb://....');
$dynamodb->put(
    'product123',
    [
        "details" => [
            "name" => "Product Name",
            "price" => 99.99,
            "inStock" => true
        ]
    ],
    $options
);
```

### NULL Values

NULL types in DynamoDB can be represented by PHP null:

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::String,
        "optional" => DynamoDbAttributeType::Null
    ]
];

$dynamodb = Factory::getInstance('dynamodb://....');
$dynamodb->put(
    'record123',
    [
        "optional" => null  // Use PHP null
    ],
    $options
);
```

### Set Types

For SET types (`StringSet`, `NumberSet`, `BinarySet`), use regular PHP arrays:

```php
<?php
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\AnyDataset\NoSql\Factory;

$options = [
    "KeyName" => "id",
    "Types" => [
        "id" => DynamoDbAttributeType::String,
        "tags" => DynamoDbAttributeType::StringSet,
        "ratings" => DynamoDbAttributeType::NumberSet
    ]
];

$dynamodb = Factory::getInstance('dynamodb://....');
$dynamodb->put(
    'post123',
    [
        "tags" => ["php", "aws", "dynamodb"],  // String set
        "ratings" => [4, 5, 3, 5]              // Number set
    ],
    $options
);
```

:::info
The DynamoDB driver handles the conversion to and from DynamoDB attribute format automatically, making it easier to work
with complex types.
:::

## Further Reading

- [AWS SDK for PHP - DynamoDB Documentation](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/dynamodb-examples.html)
- [DynamoDB Client API Reference](https://docs.aws.amazon.com/aws-sdk-php/v3/api/class-Aws.DynamoDb.DynamoDbClient.html)

----
[Open source ByJG](http://opensource.byjg.com)

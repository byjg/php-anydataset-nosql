<?php

namespace ByJG\AnyDataset\NoSql;

use Aws\DynamoDb\DynamoDbClient;
use Aws\Result;
use ByJG\AnyDataset\Core\Exception\NotImplementedException;
use ByJG\AnyDataset\Core\GenericIterator;
use ByJG\AnyDataset\NoSql\Enum\DynamoDbAttributeType;
use ByJG\Serializer\Serialize;
use ByJG\Util\Uri;
use ByJG\XmlUtil\Exception\FileException;
use ByJG\XmlUtil\Exception\XmlUtilException;
use InvalidArgumentException;
use Override;
use RuntimeException;

class AwsDynamoDbDriver implements KeyValueInterface, RegistrableInterface
{
    use AwsCredentialsTrait;

    /**
     * BatchWriteItem accepts at most 25 put/delete requests per call.
     */
    protected const BATCH_SIZE = 25;

    /**
     * How many times the UnprocessedItems of a batch are sent again before giving up.
     */
    protected const BATCH_MAX_RETRIES = 5;

    /**
     * @var DynamoDbClient
     */
    protected DynamoDbClient $dynamoDbClient;

    /**
     * @var string|array|null
     */
    protected string|array|null $table;

    /**
     * AwsDynamoDbDriver constructor.
     *
     *  dynamodb://key:secret@region/table
     *
     * @param string $connectionString
     */
    public function __construct(string $connectionString)
    {
        $uri = new Uri($connectionString);

        $defaultParameters = [
            'version'     => 'latest',
            'region'      => $uri->getHost(),
        ] + self::credentialsFromUri($uri);

        $extraParameters = [];
        parse_str($uri->getQuery(), $extraParameters);

        $dynamoDbParameters = array_merge($defaultParameters, $extraParameters);

        $this->dynamoDbClient = new DynamoDbClient($dynamoDbParameters);

        $this->table = preg_replace('~^/~', '', $uri->getPath());
    }

    /**
     * @param array $options
     * @return GenericIterator
     * @throws FileException
     * @throws XmlUtilException
     */
    #[Override]
    public function getIterator(array $options = []): GenericIterator
    {
        $data = array_merge(
            [
                'TableName' => $this->table,
            ],
            $options
        );

        if (empty($data["KeyConditions"]) && empty($data["ScanFilter"])) {
            throw new InvalidArgumentException("You must pass KeyConditions OR ScanFilter in \$options");
        }

        if (!empty($data["KeyConditions"]) && !empty($data["ScanFilter"])) {
            throw new InvalidArgumentException("You can pass only KeyConditions OR ScanFilter in \$options at time");
        }

        $items = $this->dynamoDbClient->getIterator(
            !empty($data["KeyConditions"]) ? 'Query' : 'Scan',
            $data
        );

        return new AwsDynamoDbIterator($items, $this->extractRecord(...));
    }

    protected function validateOptions($options): void
    {
        if (!isset($options["KeyName"])) {
            throw new InvalidArgumentException("KeyName is required in \$options");
        }
    }

    /**
     * Prepares data for sending to DynamoDB by converting values to DynamoDB attribute format
     * 
     * @param array $array The data to prepare
     * @param array $options The options containing type definitions
     * @return array The prepared data in DynamoDB format
     */
    protected function prepareToSend($array, $options) {
        $result = [];
        foreach ($array as $key => $val) {
            $attributeType = $this->getAttributeType($options, $key);
            $result[$key] = match ($attributeType) {
                DynamoDbAttributeType::Boolean->value => $this->prepareBooleanType($val),
                DynamoDbAttributeType::Null->value => $this->prepareNullType(),
                DynamoDbAttributeType::List->value => $this->prepareListType($val),
                DynamoDbAttributeType::Map->value => $this->prepareMapType($val),
                DynamoDbAttributeType::StringSet->value => $this->prepareStringSetType($val),
                DynamoDbAttributeType::NumberSet->value => $this->prepareNumberSetType($val),
                DynamoDbAttributeType::Number->value => $this->prepareNumberType($val),
                default => $this->prepareDefaultType($val, $attributeType),
            };
        }
        return $result;
    }

    protected function getAttributeType(array $options, string|int $key): string
    {
        $attributeType = $options['Types'][$key] ?? DynamoDbAttributeType::String->value;
        if ($attributeType instanceof DynamoDbAttributeType) {
            $attributeType = $attributeType->value;
        }
        return $attributeType;
    }

    protected function prepareBooleanType(mixed $val): array
    {
        return [DynamoDbAttributeType::Boolean->value => (bool)$val];
    }

    protected function prepareNullType(): array
    {
        return [DynamoDbAttributeType::Null->value => true];
    }

    protected function prepareListType(mixed $val): array
    {
        $formattedList = [];
        foreach ($val as $item) {
            if (is_array($item) && (isset($item['S']) || isset($item['N']) || isset($item['B']) || isset($item['BOOL']))) {
                $formattedList[] = $item;
            } elseif (is_string($item)) {
                $formattedList[] = ['S' => $item];
            } elseif (is_numeric($item)) {
                $formattedList[] = ['N' => (string)$item];
            } elseif (is_bool($item)) {
                $formattedList[] = ['BOOL' => $item];
            } elseif (is_null($item)) {
                $formattedList[] = ['NULL' => true];
            } else {
                $formattedList[] = ['S' => (string)$item];
            }
        }
        return [DynamoDbAttributeType::List->value => $formattedList];
    }

    protected function prepareMapType(mixed $val): array
    {
        if (is_array($val)) {
            $formattedMap = [];
            foreach ($val as $mapKey => $mapValue) {
                if (is_array($mapValue) && (isset($mapValue['S']) || isset($mapValue['N']) || isset($mapValue['B']) || isset($mapValue['BOOL']))) {
                    $formattedMap[$mapKey] = $mapValue;
                } elseif (is_string($mapValue)) {
                    $formattedMap[$mapKey] = ['S' => $mapValue];
                } elseif (is_numeric($mapValue)) {
                    $formattedMap[$mapKey] = ['N' => (string)$mapValue];
                } elseif (is_bool($mapValue)) {
                    $formattedMap[$mapKey] = ['BOOL' => $mapValue];
                } elseif (is_null($mapValue)) {
                    $formattedMap[$mapKey] = ['NULL' => true];
                } else {
                    $formattedMap[$mapKey] = ['S' => (string)$mapValue];
                }
            }
            return [DynamoDbAttributeType::Map->value => $formattedMap];
        }
        return ['S' => (string)$val];
    }

    protected function prepareStringSetType(mixed $val): array
    {
        $stringSet = [];
        foreach ($val as $item) {
            $stringSet[] = (string)$item;
        }
        return [DynamoDbAttributeType::StringSet->value => $stringSet];
    }

    protected function prepareNumberSetType(mixed $val): array
    {
        $numberSet = [];
        foreach ($val as $item) {
            $numberSet[] = (string)$item;
        }
        return [DynamoDbAttributeType::NumberSet->value => $numberSet];
    }

    protected function prepareNumberType(mixed $val): array
    {
        return [DynamoDbAttributeType::Number->value => (string)$val];
    }

    protected function prepareDefaultType(mixed $val, string $attributeType): array
    {
        return [$attributeType => (string)$val];
    }

    /**
     * Extracts a record from DynamoDB response format to regular array
     * 
     * @param mixed $awsResult The result from AWS
     * @return array|null The extracted record
     */
    protected function extractRecord($awsResult): ?array
    {
        $result = [];

        $raw = $awsResult;
        if ($awsResult instanceof Result) {
            $raw = $awsResult["Item"];
        }

        if (empty($raw)) {
            return null;
        }

        array_walk($raw, function($val, $key) use (&$result) {
            // Handle different attribute types
            if (isset($val[DynamoDbAttributeType::Number->value])) {
                // Convert string number to int or float
                $numberVal = (string)$val[DynamoDbAttributeType::Number->value];
                $result[$key] = is_numeric($numberVal) ? 
                    (strpos($numberVal, '.') !== false ? (float)$numberVal : (int)$numberVal) : 
                    $numberVal;
            } 
            else if (isset($val[DynamoDbAttributeType::String->value])) {
                $result[$key] = $val[DynamoDbAttributeType::String->value];
            }
            else if (isset($val[DynamoDbAttributeType::Boolean->value])) {
                $result[$key] = (bool)$val[DynamoDbAttributeType::Boolean->value];
            }
            else if (isset($val[DynamoDbAttributeType::Null->value])) {
                $result[$key] = null;
            }
            else if (isset($val[DynamoDbAttributeType::List->value])) {
                // Extract list items
                $list = [];
                foreach ($val[DynamoDbAttributeType::List->value] as $item) {
                    if (isset($item[DynamoDbAttributeType::String->value])) {
                        $list[] = $item[DynamoDbAttributeType::String->value];
                    } 
                    else if (isset($item[DynamoDbAttributeType::Number->value])) {
                        $numberVal = (string)$item[DynamoDbAttributeType::Number->value];
                        $list[] = is_numeric($numberVal) ? 
                            (strpos($numberVal, '.') !== false ? (float)$numberVal : (int)$numberVal) : 
                            $numberVal;
                    }
                    else if (isset($item[DynamoDbAttributeType::Boolean->value])) {
                        $list[] = (bool)$item[DynamoDbAttributeType::Boolean->value];
                    }
                    else if (isset($item[DynamoDbAttributeType::Null->value])) {
                        $list[] = null;
                    }
                    else {
                        // For other complex types, store as is
                        $list[] = $item;
                    }
                }
                $result[$key] = $list;
            }
            else if (isset($val[DynamoDbAttributeType::Map->value])) {
                // Extract map items
                $map = [];
                foreach ($val[DynamoDbAttributeType::Map->value] as $mapKey => $mapValue) {
                    if (isset($mapValue[DynamoDbAttributeType::String->value])) {
                        $map[$mapKey] = $mapValue[DynamoDbAttributeType::String->value];
                    } 
                    else if (isset($mapValue[DynamoDbAttributeType::Number->value])) {
                        $numberVal = (string)$mapValue[DynamoDbAttributeType::Number->value];
                        $map[$mapKey] = is_numeric($numberVal) ? 
                            (strpos($numberVal, '.') !== false ? (float)$numberVal : (int)$numberVal) : 
                            $numberVal;
                    }
                    else if (isset($mapValue[DynamoDbAttributeType::Boolean->value])) {
                        $map[$mapKey] = (bool)$mapValue[DynamoDbAttributeType::Boolean->value];
                    }
                    else if (isset($mapValue[DynamoDbAttributeType::Null->value])) {
                        $map[$mapKey] = null;
                    }
                    else {
                        // For other complex types, store as is
                        $map[$mapKey] = $mapValue;
                    }
                }
                $result[$key] = $map;
            }
            else if (isset($val[DynamoDbAttributeType::StringSet->value])) {
                $result[$key] = $val[DynamoDbAttributeType::StringSet->value];
            }
            else if (isset($val[DynamoDbAttributeType::NumberSet->value])) {
                // Convert string numbers to numbers
                $numberSet = [];
                foreach ($val[DynamoDbAttributeType::NumberSet->value] as $num) {
                    $strNum = (string)$num;
                    $numberSet[] = is_numeric($strNum) ? 
                        (strpos($strNum, '.') !== false ? (float)$strNum : (int)$strNum) : 
                        $strNum;
                }
                $result[$key] = $numberSet;
            }
            else {
                // Default fallback for other types
                $result[$key] = $val;
            }
        });

        return $result;
    }

    #[Override]
    public function get(string|int|object $key, array $options = []): ?array
    {
        $data = [
            'ConsistentRead' => true,
            'TableName' => $this->getTableNameFromOptions($options),
            'Key'       => $this->prepareKey($key, $options)
        ];

        $result = $this->dynamoDbClient->getItem($data);

        return $this->extractRecord($result);
    }

    /**
     * @param string|int|object $key
     * @param mixed $value
     * @param array $options
     * @return Result
     */
    #[Override]
    public function put(string|int|object $key, mixed $value, array $options = []): Result
    {
        $data = [
            'TableName' => $this->getTableNameFromOptions($options),
            'Item' => $this->prepareItem($key, $value, $options)
        ];

        return $this->dynamoDbClient->putItem($data);
    }

    /**
     * Puts the documents with BatchWriteItem, 25 per request.
     *
     * @param KeyValueDocument[] $keyValueArray
     * @param array $options The same options as put()
     * @return Result[] The BatchWriteItem results
     * @throws RuntimeException When DynamoDB still returns UnprocessedItems after the retries
     */
    #[Override]
    public function putBatch(array $keyValueArray, array $options = []): array
    {
        $requests = [];
        foreach ($keyValueArray as $document) {
            $requests[] = [
                'PutRequest' => [
                    'Item' => $this->prepareItem($document->getKey(), $document->getValue(), $options)
                ]
            ];
        }

        return $this->batchWrite($this->getTableNameFromOptions($options), $requests);
    }

    #[Override]
    public function remove(string|int|object $key, array $options = []): Result
    {
        $data = [
            'ConsistentRead' => true,
            'TableName' => $this->getTableNameFromOptions($options),
            'Key'       => $this->prepareKey($key, $options)
        ];

        return $this->dynamoDbClient->deleteItem($data);
    }

    #[Override]
    public function getDbConnection(): DynamoDbClient
    {
        return $this->dynamoDbClient;
    }

    /**
     * Removes the keys with BatchWriteItem, 25 per request.
     *
     * @param array<string|int|object> $keys
     * @param array $options The same options as remove()
     * @return Result[] The BatchWriteItem results
     * @throws RuntimeException When DynamoDB still returns UnprocessedItems after the retries
     */
    #[Override]
    public function removeBatch(array $keys, array $options = []): array
    {
        $requests = [];
        foreach ($keys as $key) {
            $requests[] = [
                'DeleteRequest' => [
                    'Key' => $this->prepareKey($key, $options)
                ]
            ];
        }

        return $this->batchWrite($this->getTableNameFromOptions($options), $requests);
    }

    /**
     * Sends the requests in chunks of 25 and sends the UnprocessedItems again (with a growing wait)
     * up to BATCH_MAX_RETRIES times.
     *
     * @param string $tableName
     * @param array $requests PutRequest/DeleteRequest entries
     * @return Result[]
     */
    protected function batchWrite(string $tableName, array $requests): array
    {
        $results = [];
        foreach (array_chunk($requests, self::BATCH_SIZE) as $chunk) {
            $pending = [$tableName => $chunk];
            for ($retry = 0; !empty($pending); $retry++) {
                if ($retry > self::BATCH_MAX_RETRIES) {
                    throw new RuntimeException(
                        "DynamoDB did not process " . count($pending[$tableName] ?? []) . " item(s) of the batch after " . self::BATCH_MAX_RETRIES . " retries"
                    );
                }
                if ($retry > 0) {
                    usleep(50000 * (2 ** $retry));
                }
                $result = $this->dynamoDbClient->batchWriteItem(['RequestItems' => $pending]);
                $results[] = $result;
                $pending = $result['UnprocessedItems'] ?? [];
            }
        }
        return $results;
    }

    /**
     * The key in DynamoDB format: [KeyName => [type => value]]
     */
    protected function prepareKey(string|int|object $key, array $options): array
    {
        $this->validateOptions($options);

        return $this->prepareToSend(
            [
                $options["KeyName"] => $key
            ],
            $options
        );
    }

    /**
     * The item in DynamoDB format. The key is added to the value when it is not there.
     */
    protected function prepareItem(string|int|object $key, mixed $value, array $options): array
    {
        if (is_object($value)) {
            $value = Serialize::from($value)->toArray();
        }

        $this->validateOptions($options);

        // Add the key to the value array if it doesn't exist
        if (is_array($value) && !isset($value[$options["KeyName"]])) {
            $value[$options["KeyName"]] = $key;
        }

        // Prepare the data for DynamoDB format
        return $this->prepareToSend($value, $options);
    }

    /**
     * Use the table name from options if provided, or fall back to the connection string
     */
    protected function getTableNameFromOptions(array $options): string
    {
        $tableName = $options['TableName'] ?? $this->table;

        if (empty($tableName) || !is_string($tableName)) {
            throw new InvalidArgumentException("TableName must be provided in options or in the connection string");
        }

        return $tableName;
    }

    public function getTablename(): array|string|null
    {
        return $this->table;
    }

    public function client(): DynamoDbClient
    {
        return $this->dynamoDbClient;
    }

    #[Override]
    public static function schema(): array
    {
        return ["dynamo", "dynamodb"];
    }

    /**
     * @throws NotImplementedException
     */
    #[Override]
    public function rename(string|int|object $oldKey, string|int|object $newKey): void
    {
        throw new NotImplementedException("DynamoDB cannot rename");
    }

    #[Override]
    public function has(string|int|object $key, $options = []): bool
    {
        $value = $this->get($key, $options);
        return !empty($value);
    }

    #[Override]
    public function getChunk(object|int|string $key, array $options = [], int $size = 1024, int $offset = 0): mixed
    {
        throw new NotImplementedException("DynamoDB cannot getChunk");
    }
}

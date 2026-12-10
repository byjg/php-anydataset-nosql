<?php

namespace Tests;

use Aws\MockHandler;
use Aws\Result;
use ByJG\AnyDataset\NoSql\Factory;
use ByJG\AnyDataset\NoSql\KeyValueDocument;
use ByJG\AnyDataset\NoSql\KeyValueInterface;
use ByJG\Util\Uri;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AwsS3DriverTest extends TestCase
{
    /**
     * @var KeyValueInterface|null
     */
    protected ?KeyValueInterface $object = null;

    #[\Override]
    protected function setUp(): void
    {
        $awsConnection = getenv("S3_CONNECTION");
        if (!empty($awsConnection)) {
            $this->object = $this->connect($awsConnection);
            $this->object->remove("KEY");
            $this->object->remove("ANOTHER");
        }
    }

    protected function connect(string $awsConnection): KeyValueInterface
    {
        $uri = new Uri($awsConnection);
        $uri = $uri->withQueryKeyValue("use_path_style_endpoint", "true");
        return Factory::getInstance($uri);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!empty($this->object)) {
            $this->object->remove("KEY");
            $this->object->remove("ANOTHER");
            $this->object = null;
        }
    }

    public function testBucketOperations()
    {
        if (empty($this->object)) {
            $this->markTestIncomplete("In order to test S3 you must define S3_CONNECTION");
        }

        // Get current bucket
        $iterator = $this->object->getIterator();
        $currentCount = count($iterator->toArray());

        // Add an element
        $this->object->put("KEY", "value");
        $this->object->put("ANOTHER", "other value");

        // Check new elements
        $iterator = $this->object->getIterator();
        $this->assertEquals($currentCount + 2, count($iterator->toArray()));

        // Get elements
        $elem1 = $this->object->get("KEY");
        $this->assertEquals("value", $elem1);
        $elem2 = $this->object->get("ANOTHER");
        $this->assertEquals("other value", $elem2);

        // Remove elements
        $this->object->remove("KEY");
        $this->object->remove("ANOTHER");

        // Check new elements
        $iterator = $this->object->getIterator();
        $this->assertEquals($currentCount, count($iterator->toArray()));
    }

    public function testGetChunk()
    {
        if (empty($this->object)) {
            $this->markTestIncomplete("In order to test S3 you must define S3_CONNECTION");
        }

        $this->object->put(
            "KEY",
            str_repeat("0", 256) . str_repeat("1", 256) . str_repeat("2", 250)
        );

        $part1 = $this->object->getChunk("KEY", [], 256);
        $part2 = $this->object->getChunk("KEY", [], 256, 1);
        $part3 = $this->object->getChunk("KEY", [], 256, 2);

        $this->assertEquals(str_repeat("0", 256), $part1);
        $this->assertEquals(str_repeat("1", 256), $part2);
        $this->assertEquals(str_repeat("2", 250), $part3);
    }

    public function testRename()
    {
        if (empty($this->object)) {
            $this->markTestIncomplete("In order to test S3 you must define S3_CONNECTION");
        }

        // Get current bucket
        $iterator = $this->object->getIterator();
        $currentCount = count($iterator->toArray());

        // Add an element
        $this->object->put("KEY", "value");

        // Check new elements
        $iterator = $this->object->getIterator();
        $this->assertEquals($currentCount + 1, count($iterator->toArray()));

        // Get elements
        $elem1 = $this->object->get("KEY");
        $this->assertEquals("value", $elem1);
        $this->assertFalse($this->object->has("NEW_KEY"));

        // Rename elements
        $this->object->rename("KEY", "NEW_KEY");
        $elem1 = $this->object->get("NEW_KEY");
        $this->assertEquals("value", $elem1);
        $this->assertFalse($this->object->has("KEY"));

        // Remove elements
        $this->object->remove("NEW_KEY");

        // Check new elements
        $iterator = $this->object->getIterator();
        $this->assertEquals($currentCount, count($iterator->toArray()));

    }

    public function testHas()
    {
        if (empty($this->object)) {
            $this->markTestIncomplete("In order to test S3 you must define S3_CONNECTION");
        }

        // Assert key not exists
        $this->assertFalse($this->object->has("KEY"));

        // Add an element
        $this->object->put("KEY", "value");

        // Assert key exists
        $this->assertTrue($this->object->has("KEY"));

        // Remove an element
        $this->object->remove("KEY");

        // Assert key not exists
        $this->assertFalse($this->object->has("KEY"));
    }

    public function testPutBatch()
    {
        if (empty($this->object)) {
            $this->markTestIncomplete("In order to test S3 you must define S3_CONNECTION");
        }

        $results = $this->object->putBatch([
            new KeyValueDocument("batch/1", "value 1"),
            new KeyValueDocument("batch/2", "value 2"),
            new KeyValueDocument("batch/3", "value 3"),
        ]);

        $this->assertCount(3, $results);
        $this->assertEquals("value 1", $this->object->get("batch/1"));
        $this->assertEquals("value 2", $this->object->get("batch/2"));
        $this->assertEquals("value 3", $this->object->get("batch/3"));

        $this->object->removeBatch(["batch/1", "batch/2", "batch/3"]);
    }

    public function testRemoveBatchMoreThan1000Keys()
    {
        if (empty($this->object)) {
            $this->markTestIncomplete("In order to test S3 you must define S3_CONNECTION");
        }

        // 1001 keys: DeleteObjects accepts at most 1000 per request, so this needs two requests
        $documents = [];
        for ($i = 1; $i <= 1001; $i++) {
            $documents[] = new KeyValueDocument("batch/$i", "value $i");
        }
        $this->object->putBatch($documents);
        $this->object->put("KEY", "untouched");
        $this->assertCount(1000, $this->object->getIterator(['Prefix' => 'batch/'])->toArray());

        $results = $this->object->removeBatch(array_map(fn($document) => $document->getKey(), $documents));

        $this->assertCount(2, $results);
        $this->assertCount(0, $this->object->getIterator(['Prefix' => 'batch/'])->toArray());
        $this->assertEquals("untouched", $this->object->get("KEY"));
    }

    public function testRemoveBatchThrowsWithTheKeysNotDeleted()
    {
        if (empty($this->object)) {
            $this->markTestIncomplete("In order to test S3 you must define S3_CONNECTION");
        }

        // DeleteObjects returns HTTP 200 and lists the keys it could not delete in "Errors"
        $mock = new MockHandler([
            new Result([
                'Deleted' => [['Key' => 'batch/1']],
                'Errors' => [['Key' => 'batch/2', 'Code' => 'AccessDenied', 'Message' => 'Access Denied']],
            ]),
        ]);
        // A separate connection: tearDown() still needs the real one
        $driver = $this->connect(getenv("S3_CONNECTION"));
        $driver->getDbConnection()->getHandlerList()->setHandler($mock);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("batch/2 (AccessDenied: Access Denied)");

        $driver->removeBatch(["batch/1", "batch/2"]);
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests;

use InvalidArgumentException;
use Jentry\Hydrator\Exception\CompilationException;
use Jentry\Hydrator\Exception\HydrationException;
use Jentry\Hydrator\Hydrator;
use Jentry\Hydrator\HydratorConfig;
use Jentry\Hydrator\HydratorMode;
use Jentry\Hydrator\StreamDecoder\JsonArrayStreamDecoder;
use Jentry\Hydrator\StreamDecoder\NdjsonStreamDecoder;
use Jentry\Hydrator\StreamHydrator;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\CustomerName;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(StreamHydrator::class)]
final class StreamHydratorTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/hydrator_stream_test_' . bin2hex(random_bytes(8));
        mkdir($this->cacheDir);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->cacheDir)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->cacheDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($this->cacheDir);
    }

    public function testHydrateFromJsonArrayStream(): void
    {
        $stream = $this->createStream(
            '[{"first_name":"Jane","last_name":"Doe"},{"first_name":"John","last_name":"Smith"}]',
        );

        try {
            $streamHydrator = new StreamHydrator(
                $this->createHydrator(),
                new JsonArrayStreamDecoder(chunkSize: 16),
            );

            $items = iterator_to_array($streamHydrator->hydrateFromStream($stream, CustomerName::class));

            self::assertEquals([
                0 => new CustomerName(firstName: 'Jane', lastName: 'Doe'),
                1 => new CustomerName(firstName: 'John', lastName: 'Smith'),
            ], $items);
        } finally {
            fclose($stream);
        }
    }

    public function testHydrateFromNdjsonStreamPreservesLineNumbers(): void
    {
        $stream = $this->createStream(
            "{\"id\":1,\"street\":\"Main St\"}\n\n{\"id\":2,\"street\":\"Oak Ave\"}\n",
        );

        try {
            $streamHydrator = new StreamHydrator(
                $this->createHydrator(),
                new NdjsonStreamDecoder(),
            );

            $items = iterator_to_array($streamHydrator->hydrateFromStream($stream, Address::class));

            self::assertEquals([
                1 => new Address(id: 1, street: 'Main St'),
                3 => new Address(id: 2, street: 'Oak Ave'),
            ], $items);
        } finally {
            fclose($stream);
        }
    }

    public function testHydrateFromEmptyStreamsYieldsNothing(): void
    {
        $jsonStream = $this->createStream('[]');
        $ndjsonStream = $this->createStream('');

        try {
            $hydrator = $this->createHydrator();

            $jsonHydrator = new StreamHydrator($hydrator, new JsonArrayStreamDecoder());
            $ndjsonHydrator = new StreamHydrator($hydrator, new NdjsonStreamDecoder());

            self::assertSame([], iterator_to_array($jsonHydrator->hydrateFromStream($jsonStream, Address::class)));
            self::assertSame([], iterator_to_array($ndjsonHydrator->hydrateFromStream($ndjsonStream, Address::class)));
        } finally {
            fclose($jsonStream);
            fclose($ndjsonStream);
        }
    }

    public function testRejectsInvalidStreamEagerly(): void
    {
        $streamHydrator = new StreamHydrator(
            $this->createHydrator(),
            new NdjsonStreamDecoder(),
        );

        $this->expectException(InvalidArgumentException::class);

        $streamHydrator->hydrateFromStream('not-a-stream', Address::class);
    }

    public function testRejectsInvalidClassNameEagerlyEvenOnEmptyStream(): void
    {
        $stream = $this->createStream('');

        try {
            $streamHydrator = new StreamHydrator(
                $this->createHydrator(),
                new NdjsonStreamDecoder(),
            );

            $this->expectException(CompilationException::class);

            // @phpstan-ignore-next-line
            $streamHydrator->hydrateFromStream($stream, 'Jentry\\Hydrator\\Tests\\Fixture\\NonExistentDto');
        } finally {
            fclose($stream);
        }
    }

    public function testHydrationErrorIncludesRecordIndexForJsonArray(): void
    {
        $stream = $this->createStream('[{"id":1,"street":"Main St"},{"id":2}]');

        try {
            $streamHydrator = new StreamHydrator(
                $this->createHydrator(),
                new JsonArrayStreamDecoder(),
            );

            try {
                iterator_to_array($streamHydrator->hydrateFromStream($stream, Address::class));
                self::fail('Expected HydrationException to be thrown');
            } catch (HydrationException $e) {
                self::assertSame(['[1].street'], array_keys($e->errors));
            }
        } finally {
            fclose($stream);
        }
    }

    public function testHydrationErrorIncludesLineNumberForNdjson(): void
    {
        $stream = $this->createStream("{\"id\":1,\"street\":\"Main St\"}\n\n{\"id\":\"bad\",\"street\":\"Oak Ave\"}\n");

        try {
            $streamHydrator = new StreamHydrator(
                $this->createHydrator(),
                new NdjsonStreamDecoder(),
            );

            try {
                iterator_to_array($streamHydrator->hydrateFromStream($stream, Address::class));
                self::fail('Expected HydrationException to be thrown');
            } catch (HydrationException $e) {
                self::assertSame(['[3].id'], array_keys($e->errors));
            }
        } finally {
            fclose($stream);
        }
    }

    public function testPropagatesJsonExceptionFromMalformedStream(): void
    {
        $stream = $this->createStream('[{"id":1,"street":"Main St"');

        try {
            $streamHydrator = new StreamHydrator(
                $this->createHydrator(),
                new JsonArrayStreamDecoder(),
            );

            $this->expectException(JsonException::class);

            iterator_to_array($streamHydrator->hydrateFromStream($stream, Address::class));
        } finally {
            fclose($stream);
        }
    }

    public function testHydrateMultipleSupportsStringKeysAndDoesNotWrapGeneratorThrow(): void
    {
        $hydrator = $this->createHydrator();
        $items = iterator_to_array(
            $hydrator->hydrateMultiple(
                [
                    'home' => ['id' => 1, 'street' => 'Main St'],
                    'work' => ['id' => 2, 'street' => 'Office Rd'],
                ],
                Address::class,
            ),
        );

        self::assertEquals([
            'home' => new Address(id: 1, street: 'Main St'),
            'work' => new Address(id: 2, street: 'Office Rd'),
        ], $items);

        $generator = $hydrator->hydrateMultiple(
            [
                ['id' => 1, 'street' => 'Main St'],
                ['id' => 2, 'street' => 'Office Rd'],
            ],
            Address::class,
        );

        $generator->rewind();
        self::assertEquals(new Address(id: 1, street: 'Main St'), $generator->current());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('consumer abort');

        $generator->throw(new RuntimeException('consumer abort'));
    }

    private function createHydrator(): Hydrator
    {
        return new Hydrator(new HydratorConfig($this->cacheDir, HydratorMode::TEST));
    }

    /**
     * @return resource
     */
    private function createStream(string $content): mixed
    {
        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            self::fail('Failed to open memory stream.');
        }

        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}

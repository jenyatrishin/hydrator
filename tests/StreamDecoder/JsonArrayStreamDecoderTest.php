<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\StreamDecoder;

use InvalidArgumentException;
use Jentry\Hydrator\StreamDecoder\JsonArrayStreamDecoder;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(JsonArrayStreamDecoder::class)]
final class JsonArrayStreamDecoderTest extends TestCase
{
    public function testRejectsInvalidChunkSize(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new JsonArrayStreamDecoder(chunkSize: 0);
    }

    public function testRejectsInvalidMaxObjectSize(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new JsonArrayStreamDecoder(maxObjectSize: 0);
    }

    public function testRejectsNonResourceStreamEagerly(): void
    {
        $decoder = new JsonArrayStreamDecoder();

        $this->expectException(InvalidArgumentException::class);

        $decoder->decode('not-a-stream');
    }

    public function testRejectsClosedStreamResourceEagerly(): void
    {
        $stream = $this->createStream('[]');
        fclose($stream);

        $decoder = new JsonArrayStreamDecoder();

        $this->expectException(InvalidArgumentException::class);

        $decoder->decode($stream);
    }

    #[DataProvider('chunkSizeProvider')]
    public function testDecodesEmptyArray(int $chunkSize): void
    {
        $stream = $this->createStream(" \r\n [ \t\n ] \r\n ");

        try {
            $decoder = new JsonArrayStreamDecoder(chunkSize: $chunkSize);
            $items = iterator_to_array($decoder->decode($stream));

            self::assertSame([], $items);
        } finally {
            fclose($stream);
        }
    }

    #[DataProvider('chunkSizeProvider')]
    public function testDecodesComplexObjectsEscapesNestedBracesAndUtf8AcrossChunkBoundaries(int $chunkSize): void
    {
        $payload = <<<'JSON'
          [
            {},
            {
              "id": 1,
              "text": "hello \"world\" \\\" {not} } [object]",
              "trailing_backslash": "path\\to\\dir\\",
              "nested": {"a": {"b": [1, 2, {"c": "Иван 🚀"}]}},
              "flag": true,
              "empty": null
            },
            {"id": 2, "name": "Second"}
          ]
        JSON;

        $stream = $this->createStream($payload);

        try {
            $decoder = new JsonArrayStreamDecoder(chunkSize: $chunkSize);
            $items = iterator_to_array($decoder->decode($stream));

            self::assertSame([
                0 => [],
                1 => [
                    'id' => 1,
                    'text' => 'hello "world" \\" {not} } [object]',
                    'trailing_backslash' => 'path\\to\\dir\\',
                    'nested' => ['a' => ['b' => [1, 2, ['c' => 'Иван 🚀']]]],
                    'flag' => true,
                    'empty' => null,
                ],
                2 => [
                    'id' => 2,
                    'name' => 'Second',
                ],
            ], $items);
        } finally {
            fclose($stream);
        }
    }

    public function testAllowsStreamLargerThanMaxObjectSizeWhenEachObjectFits(): void
    {
        $payload = '[{"a":1},{"b":2},{"c":3}]';
        $stream = $this->createStream($payload);

        try {
            // Each object is 7 bytes; total stream is 25 bytes
            $decoder = new JsonArrayStreamDecoder(chunkSize: 3, maxObjectSize: 7);
            $items = iterator_to_array($decoder->decode($stream));

            self::assertSame([
                ['a' => 1],
                ['b' => 2],
                ['c' => 3],
            ], $items);
        } finally {
            fclose($stream);
        }
    }

    public function testThrowsWhenSingleObjectExceedsMaxObjectSizeWithinOneChunk(): void
    {
        $stream = $this->createStream('[{"a":"0123456789"}]');

        try {
            $decoder = new JsonArrayStreamDecoder(chunkSize: 8192, maxObjectSize: 10);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIsOrContains('maximum allowed size');

            iterator_to_array($decoder->decode($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testThrowsWhenUnclosedObjectExceedsMaxObjectSizeAcrossChunks(): void
    {
        $stream = $this->createStream('[{"a":"' . str_repeat('x', 100));

        try {
            $decoder = new JsonArrayStreamDecoder(chunkSize: 8, maxObjectSize: 20);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIsOrContains('maximum allowed size');

            iterator_to_array($decoder->decode($stream));
        } finally {
            fclose($stream);
        }
    }

    #[DataProvider('malformedJsonProvider')]
    public function testRejectsMalformedStreams(string $payload, int $chunkSize): void
    {
        $stream = $this->createStream($payload);

        try {
            $decoder = new JsonArrayStreamDecoder(chunkSize: $chunkSize);

            $this->expectException(JsonException::class);

            iterator_to_array($decoder->decode($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testSupportsEarlyStopWithoutConsumingEntireStream(): void
    {
        $stream = $this->createStream('[{"id":1},{"id":2},{"id":3}]');

        try {
            $decoder = new JsonArrayStreamDecoder(chunkSize: 10);
            $first = null;

            foreach ($decoder->decode($stream) as $idx => $item) {
                $first = [$idx, $item];
                break;
            }

            self::assertSame([0, ['id' => 1]], $first);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function chunkSizeProvider(): iterable
    {
        yield 'chunk 1 byte' => [1];
        yield 'chunk 2 bytes' => [2];
        yield 'chunk 3 bytes' => [3];
        yield 'chunk 7 bytes' => [7];
        yield 'chunk 8192 bytes' => [8192];
    }

    /**
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function malformedJsonProvider(): iterable
    {
        yield 'empty stream' => ['', 8192];
        yield 'whitespace only' => [" \r\n\t ", 2];
        yield 'top-level object instead of array' => ['{"id":1}', 8192];
        yield 'unclosed empty array' => ['[', 1];
        yield 'unclosed array after object' => ['[{"id":1}', 3];
        yield 'unclosed array after comma' => ['[{"id":1},', 3];
        yield 'truncated object at eof' => ['[{"id":1},{"id":2', 4];
        yield 'truncated string inside object' => ['[{"a":"hello', 4];
        yield 'trailing comma' => ['[{"id":1},]', 8192];
        yield 'missing comma between objects' => ['[{"id":1}{"id":2}]', 8192];
        yield 'scalar element in array' => ['[1, 2]', 8192];
        yield 'null element after object' => ['[{"id":1}, null]', 8192];
        yield 'nested array element' => ['[[1, 2]]', 8192];
        yield 'trailing garbage after array' => ['[{"id":1}] extra', 5];
        yield 'concatenated arrays' => ['[{"id":1}][{"id":2}]', 8192];
        yield 'invalid json inside object' => ['[{"id": invalid}]', 8192];
        yield 'unbalanced bracket inside object' => ['[{"a": [1, 2}]', 8192];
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

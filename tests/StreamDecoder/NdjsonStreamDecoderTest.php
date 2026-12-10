<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\StreamDecoder;

use InvalidArgumentException;
use Jentry\Hydrator\StreamDecoder\NdjsonStreamDecoder;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(NdjsonStreamDecoder::class)]
final class NdjsonStreamDecoderTest extends TestCase
{
    public function testRejectsInvalidMaxLineLength(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NdjsonStreamDecoder(maxLineLength: 0);
    }

    public function testRejectsNonResourceStreamEagerly(): void
    {
        $decoder = new NdjsonStreamDecoder();

        $this->expectException(InvalidArgumentException::class);

        $decoder->decode('not-a-stream');
    }

    public function testRejectsClosedStreamResourceEagerly(): void
    {
        $stream = $this->createStream('');
        fclose($stream);

        $decoder = new NdjsonStreamDecoder();

        $this->expectException(InvalidArgumentException::class);

        $decoder->decode($stream);
    }

    public function testDecodesEmptyAndWhitespaceOnlyStreams(): void
    {
        $emptyStream = $this->createStream('');
        $whitespaceStream = $this->createStream("\n  \r\n\t\n");

        try {
            $decoder = new NdjsonStreamDecoder();

            self::assertSame([], iterator_to_array($decoder->decode($emptyStream)));
            self::assertSame([], iterator_to_array($decoder->decode($whitespaceStream)));
        } finally {
            fclose($emptyStream);
            fclose($whitespaceStream);
        }
    }

    public function testDecodesValidNdjsonWithBlankLinesCrlfEmptyObjectAndUtf8(): void
    {
        $payload = "{\"id\":1,\"name\":\"Иван 🚀\"}\r\n"
            . "\n"
            . "   \r\n"
            . "{}\n"
            . "  {\"id\":2,\"nested\":{\"ok\":true}}  ";

        $stream = $this->createStream($payload);

        try {
            $decoder = new NdjsonStreamDecoder();
            $items = iterator_to_array($decoder->decode($stream));

            self::assertSame([
                1 => ['id' => 1, 'name' => 'Иван 🚀'],
                4 => [],
                5 => ['id' => 2, 'nested' => ['ok' => true]],
            ], $items);
        } finally {
            fclose($stream);
        }
    }

    #[DataProvider('exactBoundaryLineProvider')]
    public function testAcceptsLinesAtExactMaxLineLengthBoundary(string $line, string $ending, int $maxLineLength): void
    {
        $stream = $this->createStream($line . $ending);

        try {
            $decoder = new NdjsonStreamDecoder(maxLineLength: $maxLineLength);
            $items = iterator_to_array($decoder->decode($stream));

            self::assertCount(1, $items);
            self::assertArrayHasKey(1, $items);
            self::assertSame(json_decode($line, true, 512, JSON_THROW_ON_ERROR), $items[1]);
        } finally {
            fclose($stream);
        }
    }

    public function testDecodesLinesLargerThanInternalReadChunk(): void
    {
        $longValue = str_repeat('a', 20_000);
        $line1 = '{"data":"' . $longValue . '"}';
        $line2 = '{"id":2}';
        $stream = $this->createStream($line1 . "\r\n" . $line2);

        try {
            $decoder = new NdjsonStreamDecoder(maxLineLength: 30_000);
            $items = iterator_to_array($decoder->decode($stream));

            self::assertSame([
                1 => ['data' => $longValue],
                2 => ['id' => 2],
            ], $items);
        } finally {
            fclose($stream);
        }
    }

    #[DataProvider('oversizedLineProvider')]
    public function testThrowsRuntimeExceptionWhenLineExceedsMaxLineLength(
        string $payload,
        int $maxLineLength,
        int $expectedLineNumber,
    ): void {
        $stream = $this->createStream($payload);

        try {
            $decoder = new NdjsonStreamDecoder(maxLineLength: $maxLineLength);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIsOrContains("Line {$expectedLineNumber} exceeds maximum allowed length");

            iterator_to_array($decoder->decode($stream));
        } finally {
            fclose($stream);
        }
    }

    #[DataProvider('invalidLineProvider')]
    public function testRejectsMalformedAndNonObjectLines(string $payload): void
    {
        $stream = $this->createStream($payload);

        try {
            $decoder = new NdjsonStreamDecoder();

            $this->expectException(JsonException::class);

            iterator_to_array($decoder->decode($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testSupportsEarlyStopWithoutConsumingEntireStream(): void
    {
        $stream = $this->createStream("{\"id\":1}\n{\"id\":2}\nnot-json");

        try {
            $decoder = new NdjsonStreamDecoder();
            $first = null;

            foreach ($decoder->decode($stream) as $lineNumber => $item) {
                $first = [$lineNumber, $item];
                break;
            }

            self::assertSame([1, ['id' => 1]], $first);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: int}>
     */
    public static function exactBoundaryLineProvider(): iterable
    {
        // '{"a":1}' is 7 bytes
        yield 'short line with lf' => ['{"a":1}', "\n", 7];
        yield 'short line with crlf' => ['{"a":1}', "\r\n", 7];
        yield 'short line at eof without newline' => ['{"a":1}', '', 7];

        // Exact 8192-byte internal read chunk boundary: '{"a":"' (6) + 8184 'x' + '"}' (2) = 8192 bytes
        $chunkBoundaryLine = '{"a":"' . str_repeat('x', 8184) . '"}';
        yield '8192-byte line with lf' => [$chunkBoundaryLine, "\n", 8192];
        yield '8192-byte line with crlf' => [$chunkBoundaryLine, "\r\n", 8192];
        yield '8192-byte line at eof' => [$chunkBoundaryLine, '', 8192];
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: int}>
     */
    public static function oversizedLineProvider(): iterable
    {
        // '{"a":12}' is 8 bytes, max is 7
        yield 'exceeds by 1 byte with lf' => ["{\"a\":12}\n", 7, 1];
        yield 'exceeds by 1 byte with crlf' => ["{\"a\":12}\r\n", 7, 1];
        yield 'exceeds by 1 byte at eof' => ['{"a":12}', 7, 1];
        yield 'exceeds on second line' => ["{\"a\":1}\n{\"b\":\"" . str_repeat('x', 50) . "\"}\n", 10, 2];
        yield 'exceeds across 8192-byte chunk boundary' => ['{"a":"' . str_repeat('x', 8185) . "\"}\n", 8192, 1];
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidLineProvider(): iterable
    {
        yield 'json integer' => ["123\n"];
        yield 'json string' => ["\"hello\"\n"];
        yield 'json bool' => ["true\n"];
        yield 'json null' => ["null\n"];
        yield 'empty json array' => ["[]\n"];
        yield 'json list array' => ["[1, 2, 3]\n"];
        yield 'truncated json object' => ["{\"id\":1\n"];
        yield 'two objects on one line' => ["{\"id\":1} {\"id\":2}\n"];
        yield 'invalid syntax' => ["{invalid}\n"];
        yield 'leading null byte' => ["\x00{\"id\":1}\n"];
        yield 'leading vertical tab' => ["\v{\"id\":1}\n"];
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

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\StreamDecoder;

use Generator;
use InvalidArgumentException;
use Jentry\Hydrator\StreamDecoderInterface;
use JsonException;
use RuntimeException;

final readonly class NdjsonStreamDecoder implements StreamDecoderInterface
{
    private const int READ_CHUNK_SIZE = 8192;
    private const string WHITESPACE_CHARS = " \t\r\n";

    /** @var int<1, max> */
    private int $maxLineLength;

    /**
     * @param int $maxLineLength Maximum allowed length of a single line in bytes, excluding line ending (must be >= 1)
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        int $maxLineLength = 65536,
    ) {
        if ($maxLineLength < 1) {
            throw new InvalidArgumentException('Max line length must be at least 1 byte.');
        }

        $this->maxLineLength = $maxLineLength;
    }

    /**
     * @return Generator<int, array<string, mixed>>
     *
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws RuntimeException
     */
    public function decode(mixed $stream): Generator
    {
        if (!\is_resource($stream) || \get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('Expected a valid stream resource.');
        }

        return $this->doDecode($stream);
    }

    /**
     * @param resource $stream
     * @return Generator<int, array<string, mixed>>
     *
     * @throws JsonException
     * @throws RuntimeException
     */
    private function doDecode(mixed $stream): Generator
    {
        $lineNumber = 0;

        while (!\feof($stream)) {
            $lineNumber++;
            $line = $this->readLine($stream, $lineNumber);
            if ($line === null) {
                break;
            }

            if (\str_ends_with($line, "\r\n")) {
                $lineContent = \substr($line, 0, -2);
            } elseif (\str_ends_with($line, "\n")) {
                $lineContent = \substr($line, 0, -1);
            } else {
                $lineContent = $line;
            }

            if (\strlen($lineContent) > $this->maxLineLength) {
                throw new RuntimeException(
                    \sprintf('Line %d exceeds maximum allowed length of %d bytes.', $lineNumber, $this->maxLineLength),
                );
            }

            $trimmed = \trim($lineContent, self::WHITESPACE_CHARS);
            if ($trimmed === '') {
                continue;
            }

            if ($trimmed[0] !== '{') {
                throw new JsonException(\sprintf('Expected JSON object on line %d.', $lineNumber));
            }

            $data = \json_decode($trimmed, associative: true, depth: 512, flags: \JSON_THROW_ON_ERROR);
            if (!\is_array($data)) {
                throw new JsonException(\sprintf('Expected JSON object on line %d.', $lineNumber));
            }

            /** @var array<string, mixed> $data */
            yield $lineNumber => $data;
        }
    }

    /**
     * @param resource $stream
     * @throws RuntimeException
     */
    private function readLine(mixed $stream, int $lineNumber): ?string
    {
        $line = '';
        $lineBytes = 0;

        while (true) {
            $remaining = $this->maxLineLength - $lineBytes;
            $readBytes = $remaining >= self::READ_CHUNK_SIZE
                ? self::READ_CHUNK_SIZE
                : \max(1, $remaining + 2);

            $chunk = \fgets($stream, $readBytes + 1);
            if ($chunk === false) {
                $meta = \stream_get_meta_data($stream);
                if ($meta['timed_out']) {
                    throw new RuntimeException('Stream read timed out.');
                }

                if (!\feof($stream)) {
                    throw new RuntimeException('Failed to read from stream.');
                }

                return $line === '' ? null : $line;
            }

            $line = $line === '' ? $chunk : $line . $chunk;
            $lineBytes += \strlen($chunk);

            if (\str_ends_with($chunk, "\n")) {
                return $line;
            }

            if ($lineBytes - 1 > $this->maxLineLength) {
                throw new RuntimeException(
                    \sprintf('Line %d exceeds maximum allowed length of %d bytes.', $lineNumber, $this->maxLineLength),
                );
            }

            if (\feof($stream)) {
                return $line;
            }
        }
    }
}

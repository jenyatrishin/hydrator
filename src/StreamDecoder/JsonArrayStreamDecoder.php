<?php
declare(strict_types=1);

namespace Jentry\Hydrator\StreamDecoder;

use Generator;
use InvalidArgumentException;
use Jentry\Hydrator\StreamDecoderInterface;
use JsonException;
use RuntimeException;

final readonly class JsonArrayStreamDecoder implements StreamDecoderInterface
{
    private const int STATE_BEFORE_ARRAY = 0;
    private const int STATE_EXPECT_ELEMENT_OR_END = 1;
    private const int STATE_EXPECT_COMMA_OR_END = 2;
    private const int STATE_EXPECT_ELEMENT = 3;
    private const int STATE_AFTER_ARRAY = 4;

    private const string WHITESPACE_CHARS = " \t\r\n";

    /** @var int<1, max> */
    private int $chunkSize;

    /** @var int<1, max> */
    private int $maxObjectSize;

    /**
     * @param int $chunkSize Read buffer size in bytes (must be >= 1)
     * @param int $maxObjectSize Maximum allowed size of a single JSON object in bytes (must be >= 1)
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        int $chunkSize = 8192,
        int $maxObjectSize = 10_485_760,
    ) {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Chunk size must be at least 1 byte.');
        }

        if ($maxObjectSize < 1) {
            throw new InvalidArgumentException('Max object size must be at least 1 byte.');
        }

        $this->chunkSize = $chunkSize;
        $this->maxObjectSize = $maxObjectSize;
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
        $buffer = '';
        $cursor = 0;
        $state = self::STATE_BEFORE_ARRAY;
        $objectStart = null;
        $depth = 0;
        $inString = false;
        $escape = false;
        $index = 0;

        while (!\feof($stream)) {
            $chunk = \fread($stream, $this->chunkSize);
            if ($chunk === false) {
                throw new RuntimeException('Failed to read from stream.');
            }

            if ($chunk === '') {
                $meta = \stream_get_meta_data($stream);
                if ($meta['timed_out']) {
                    throw new RuntimeException('Stream read timed out.');
                }

                if (!$meta['blocked'] && !\feof($stream)) {
                    throw new RuntimeException('Non-blocking stream returned no data before EOF.');
                }

                break;
            }

            $buffer .= $chunk;
            $totalLen = \strlen($buffer);

            while ($cursor < $totalLen) {
                if ($objectStart !== null) {
                    if ($inString) {
                        if ($escape) {
                            $escape = false;
                            $cursor++;
                            continue;
                        }

                        $cursor += \strcspn($buffer, '"\\', $cursor);
                        if ($cursor >= $totalLen) {
                            break;
                        }

                        if ($buffer[$cursor] === '\\') {
                            $escape = true;
                        } else {
                            $inString = false;
                        }
                        $cursor++;
                        continue;
                    }

                    $cursor += \strcspn($buffer, '"{}', $cursor);
                    if ($cursor >= $totalLen) {
                        break;
                    }

                    $char = $buffer[$cursor];
                    if ($char === '"') {
                        $inString = true;
                        $cursor++;
                        continue;
                    }

                    if ($char === '{') {
                        $depth++;
                        $cursor++;
                        continue;
                    }

                    $depth--;
                    if ($depth === 0) {
                        $objectLen = $cursor - $objectStart + 1;
                        if ($objectLen > $this->maxObjectSize) {
                            throw new RuntimeException(
                                \sprintf('JSON object exceeds maximum allowed size of %d bytes.', $this->maxObjectSize),
                            );
                        }

                        $jsonObject = \substr($buffer, $objectStart, $objectLen);
                        $cursor++;
                        $objectStart = null;
                        $state = self::STATE_EXPECT_COMMA_OR_END;

                        $decoded = \json_decode($jsonObject, true, 512, \JSON_THROW_ON_ERROR);
                        if (!\is_array($decoded)) {
                            throw new JsonException('Expected JSON object element.');
                        }

                        /** @var array<string, mixed> $decoded */
                        yield $index++ => $decoded;
                        continue;
                    }

                    $cursor++;
                    continue;
                }

                $cursor += \strspn($buffer, self::WHITESPACE_CHARS, $cursor);
                if ($cursor >= $totalLen) {
                    break;
                }

                $char = $buffer[$cursor];

                if ($state === self::STATE_BEFORE_ARRAY) {
                    if ($char !== '[') {
                        throw new JsonException('Expected "[" at start of JSON array stream.');
                    }
                    $state = self::STATE_EXPECT_ELEMENT_OR_END;
                    $cursor++;
                } elseif ($state === self::STATE_EXPECT_ELEMENT_OR_END) {
                    if ($char === ']') {
                        $state = self::STATE_AFTER_ARRAY;
                        $cursor++;
                    } elseif ($char === '{') {
                        $objectStart = $cursor;
                        $depth = 1;
                        $cursor++;
                    } else {
                        throw new JsonException('Expected JSON object ("{") or "]" in JSON array stream.');
                    }
                } elseif ($state === self::STATE_EXPECT_COMMA_OR_END) {
                    if ($char === ',') {
                        $state = self::STATE_EXPECT_ELEMENT;
                        $cursor++;
                    } elseif ($char === ']') {
                        $state = self::STATE_AFTER_ARRAY;
                        $cursor++;
                    } else {
                        throw new JsonException('Expected "," or "]" after JSON object.');
                    }
                } elseif ($state === self::STATE_EXPECT_ELEMENT) {
                    if ($char !== '{') {
                        throw new JsonException('Expected JSON object ("{") after ",".');
                    }
                    $objectStart = $cursor;
                    $depth = 1;
                    $cursor++;
                } else {
                    throw new JsonException('Unexpected trailing data after JSON array.');
                }
            }

            if ($objectStart !== null) {
                if ($objectStart > 0) {
                    $buffer = \substr($buffer, $objectStart);
                    $cursor -= $objectStart;
                    $objectStart = 0;
                }

                if (\strlen($buffer) >= $this->maxObjectSize) {
                    throw new RuntimeException(
                        \sprintf('JSON object exceeds maximum allowed size of %d bytes.', $this->maxObjectSize),
                    );
                }
            } else {
                $buffer = '';
                $cursor = 0;
            }
        }

        if ($objectStart !== null) {
            throw new JsonException('Unexpected end of stream: unclosed JSON object.');
        }

        if ($state === self::STATE_BEFORE_ARRAY) {
            throw new JsonException('Unexpected end of stream: expected JSON array.');
        }

        if ($state !== self::STATE_AFTER_ARRAY) {
            throw new JsonException('Unexpected end of stream: unclosed JSON array.');
        }
    }
}

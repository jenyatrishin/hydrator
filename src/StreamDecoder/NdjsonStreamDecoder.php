<?php
declare(strict_types=1);

namespace Jentry\Hydrator\StreamDecoder;

use Jentry\Hydrator\StreamDecoderInterface;

final class NdjsonStreamDecoder implements StreamDecoderInterface
{
    /**
     * @param int<1, max> $maxLineLength
     */
    public function __construct(
        private readonly int $maxLineLength = 65536,
    ) {}

    public function decode(mixed $stream): \Generator
    {
        if (!\is_resource($stream) || \get_resource_type($stream) !== 'stream') {
            throw new \InvalidArgumentException('Expected a valid stream resource.');
        }

        $lineNumber = 0;
        while (($line = \fgets($stream, $this->maxLineLength)) !== false) {
            $lineNumber++;
            $trimmed = \trim($line);

            if ($trimmed === '') {
                continue;
            }

            /** @var array<string, mixed> $data */
            $data = \json_decode($trimmed, associative: true, flags: \JSON_THROW_ON_ERROR);

            yield $lineNumber => $data;
        }
    }
}

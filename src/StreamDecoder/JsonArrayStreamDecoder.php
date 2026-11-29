<?php
declare(strict_types=1);

namespace Jentry\Hydrator\StreamDecoder;

use Jentry\Hydrator\StreamDecoderInterface;

final class JsonArrayStreamDecoder implements StreamDecoderInterface
{
    public function __construct(
        private int $chunkSize = 8192,
    ) {}

    public function decode(mixed $stream): \Generator
    {
        if (!\is_resource($stream) || \get_resource_type($stream) !== 'stream') {
            throw new \InvalidArgumentException('Expected a valid stream resource.');
        }

        $buffer = '';
        $depth = 0;
        $inString = false;
        $escape = false;
        $objectStart = null;
        $index = 0;

        while (!\feof($stream)) {
            $chunk = \fread($stream, $this->chunkSize);
            if ($chunk === false || $chunk === '') {
                break;
            }

            $prevLen = \strlen($buffer);
            $buffer .= $chunk;
            $totalLen = \strlen($buffer);

            for ($i = $prevLen; $i < $totalLen; $i++) {
                $char = $buffer[$i];

                if ($escape) {
                    $escape = false;
                    continue;
                }

                if ($char === '\\' && $inString) {
                    $escape = true;
                    continue;
                }

                if ($char === '"') {
                    $inString = !$inString;
                    continue;
                }

                if ($inString) {
                    continue;
                }

                if ($char === '{') {
                    if ($depth === 0) {
                        $objectStart = $i;
                    }
                    $depth++;
                } elseif ($char === '}') {
                    $depth--;
                    if ($depth === 0 && $objectStart !== null) {
                        $jsonObject = \substr($buffer, $objectStart, $i - $objectStart + 1);

                        /** @var array<string, mixed> $decoded */
                        $decoded = \json_decode($jsonObject, true, 512, \JSON_THROW_ON_ERROR);
                        yield $index++ => $decoded;

                        // Очищаем обработанную часть буфера, чтобы не расти в памяти
                        $buffer = \substr($buffer, $i + 1);
                        $totalLen = \strlen($buffer);
                        $i = -1; // Сброс индекса под урезанный буфер
                        $objectStart = null;
                    }
                }
            }
        }
    }
}
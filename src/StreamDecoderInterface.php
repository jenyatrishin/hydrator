<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

interface StreamDecoderInterface
{
    /**
     * @return \Generator<int, array<string, mixed>>
     *
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    public function decode(mixed $stream): \Generator;
}

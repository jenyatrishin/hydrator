<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

interface StreamDecoderInterface
{
    public function decode(mixed $stream): \Generator;
}
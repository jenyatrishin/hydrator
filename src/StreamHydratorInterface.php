<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

interface StreamHydratorInterface
{
    public function hydrateFromStream(mixed $stream, string $className): \Generator;
}
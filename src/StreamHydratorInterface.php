<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

use InvalidArgumentException;
use Jentry\Hydrator\Exception\CompilationException;
use Jentry\Hydrator\Exception\HydrationException;
use JsonException;
use RuntimeException;

interface StreamHydratorInterface
{
    /**
     * @template T of object
     * @param mixed $stream
     * @param class-string<T> $className
     * @return \Generator<int, T>
     * @throws InvalidArgumentException
     * @throws CompilationException
     * @throws HydrationException
     * @throws JsonException
     * @throws RuntimeException
     */
    public function hydrateFromStream(mixed $stream, string $className): \Generator;
}

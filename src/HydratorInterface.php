<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

use Jentry\Hydrator\Exception\CompilationException;
use Jentry\Hydrator\Exception\HydrationException;
use JsonException;

interface HydratorInterface
{
    /**
     * @template T of object
     * @param array<string, mixed> $data
     * @param class-string<T> $className
     * @return T
     * @throws CompilationException
     * @throws HydrationException
     */
    public function hydrate(array $data, string $className): object;

    /**
     * @template T of object
     * @template TKey of array-key
     * @param iterable<TKey, array<string, mixed>> $data
     * @param class-string<T> $className
     * @return \Generator<TKey, T>
     * @throws CompilationException
     * @throws HydrationException
     */
    public function hydrateMultiple(iterable $data, string $className): \Generator;

    /**
     * @template T of object
     * @param T $dto
     * @param array<string, mixed> $changes
     * @return T
     * @throws CompilationException
     * @throws HydrationException
     */
    public function patch(object $dto, array $changes): object;

    /**
     * Convert DTO to an associative array.
     *
     * @param object $dto
     * @return array<string, mixed>
     * @throws CompilationException
     * @throws HydrationException
     */
    public function extract(object $dto): array;

    /**
     * Serialize DTO to a JSON string.
     *
     * @param object $dto
     * @param int $flags
     * @return string
     * @throws CompilationException
     * @throws HydrationException
     * @throws JsonException
     */
    public function toJson(object $dto, int $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE): string;

    /**
     * Pre-compile and cache closures for a DTO class and its nested DTO dependencies.
     *
     * @param class-string $className
     * @throws CompilationException
     */
    public function warmup(string $className): void;
}

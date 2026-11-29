<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

use Jentry\Hydrator\Exception\HydrationException;

interface HydratorInterface
{
    /**
     * @template T of object
     * @param array<string, mixed> $data
     * @param class-string<T> $className
     * @return T
     * @throws HydrationException
     */
    public function hydrate(array $data, string $className): object;

    /**
     * @template T of object
     * @param T $dto
     * @param array<string, mixed> $changes
     * @return T
     * @throws HydrationException
     */
    public function patch(object $dto, array $changes): object;

    /**
     * Convert dto to array
     *
     * @template T of object
     * @param T $dto
     * @return array<string, mixed>
     * @throws HydrationException
     */
    public function extract(object $dto): array;

    /**
     * Serialization dto to json string
     *
     * @template T of object
     * @param T $dto
     * @param int $flags
     * @return string
     * @throws HydrationException
     */
    public function toJson(object $dto, int $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE): string;
}
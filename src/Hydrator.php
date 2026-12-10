<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Exception;
use Fiber;
use Jentry\Hydrator\Compiler\ClosureCompiler;
use Jentry\Hydrator\Compiler\FileCache;
use Jentry\Hydrator\Exception\CompilationException;
use Jentry\Hydrator\Exception\HydrationException;
use Jentry\Hydrator\Metadata\ReflectionExtractor;
use JsonException;
use ReflectionClass;
use RuntimeException;
use Throwable;
use TypeError;
use UnitEnum;

/**
 * @phpstan-import-type CompiledEntry from FileCache
 */
final class Hydrator implements HydratorInterface
{
    private const int MAX_EXTRACT_DEPTH = 512;

    /** @var array<string, array<int, true>> */
    private static array $extractStacks = [];

    private FileCache $cache;

    /**
     * @throws RuntimeException
     */
    public function __construct(
        HydratorConfig $hydratorConfig,
        private ReflectionExtractor $extractor = new ReflectionExtractor(),
        private ClosureCompiler $compiler = new ClosureCompiler(),
        ?FileCache $cache = null,
    ) {
        $this->cache = $cache ?? new FileCache(
            $hydratorConfig->cacheDir,
            HydratorMode::shouldReload($hydratorConfig->mode),
        );
    }

    /**
     * @template T of object
     * @param array<string, mixed> $data
     * @param class-string<T> $className
     * @return T
     * @throws CompilationException
     * @throws HydrationException
     */
    public function hydrate(array $data, string $className): object
    {
        $entry = $this->getCompiledEntry($className);

        try {
            /** @var T $result */
            $result = ($entry['hydrator'])($data, $this);

            return $result;
        } catch (CompilationException|HydrationException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new HydrationException(['hydrate' => $e->getMessage()], $e);
        }
    }

    /**
     * @template T of object
     * @template TKey of array-key
     * @param iterable<TKey, array<string, mixed>> $data
     * @param class-string<T> $className
     * @return \Generator<TKey, T>
     * @throws CompilationException
     * @throws HydrationException
     */
    public function hydrateMultiple(iterable $data, string $className): \Generator
    {
        $entry = $this->getCompiledEntry($className);

        /** @var \Generator<TKey, T> $generator */
        $generator = $this->doHydrateMultiple($data, $entry['hydrator']);

        return $generator;
    }

    /**
     * @template TKey of array-key
     * @param iterable<TKey, array<string, mixed>> $data
     * @param Closure(array<string, mixed>, Hydrator): object $hydrator
     * @return \Generator<TKey, object>
     * @throws CompilationException
     * @throws HydrationException
     */
    private function doHydrateMultiple(iterable $data, Closure $hydrator): \Generator
    {
        foreach ($data as $key => $entityData) {
            try {
                $res = $hydrator($entityData, $this);
            } catch (CompilationException $e) {
                throw $e;
            } catch (HydrationException $e) {
                $prefixed = [];
                foreach ($e->errors as $path => $msg) {
                    $prefixed["[{$key}].{$path}"] = $msg;
                }
                throw new HydrationException($prefixed, $e);
            } catch (Exception|TypeError $e) {
                throw new HydrationException(["[{$key}].hydrate" => $e->getMessage()], $e);
            }

            yield $key => $res;
        }
    }

    /**
     * @template T of object
     * @param T $dto
     * @param array<string, mixed> $changes
     * @return T
     * @throws CompilationException
     * @throws HydrationException
     */
    public function patch(object $dto, array $changes): object
    {
        $entry = $this->getCompiledEntry($dto::class);

        try {
            /** @var T $result */
            $result = ($entry['patcher'])($dto, $changes, $this);

            return $result;
        } catch (CompilationException|HydrationException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new HydrationException(['patch' => $e->getMessage()], $e);
        }
    }

    /**
     * Convert DTO to an associative array.
     *
     * @param object $dto
     * @return array<string, mixed>
     * @throws CompilationException
     * @throws HydrationException
     */
    public function extract(object $dto): array
    {
        $entry = $this->getCompiledEntry($dto::class);

        $fiber = Fiber::getCurrent();
        $scopeKey = spl_object_id($this) . ':' . ($fiber !== null ? spl_object_id($fiber) : 0);
        $objectId = spl_object_id($dto);

        if (isset(self::$extractStacks[$scopeKey][$objectId])) {
            throw new HydrationException([
                'extract' => sprintf('Circular reference detected while extracting "%s".', $dto::class),
            ]);
        }

        if (isset(self::$extractStacks[$scopeKey]) && count(self::$extractStacks[$scopeKey]) >= self::MAX_EXTRACT_DEPTH) {
            throw new HydrationException([
                'extract' => sprintf(
                    'Maximum extraction depth of %d exceeded while extracting "%s".',
                    self::MAX_EXTRACT_DEPTH,
                    $dto::class,
                ),
            ]);
        }

        self::$extractStacks[$scopeKey][$objectId] = true;

        try {
            return ($entry['extractor'])($dto, $this);
        } catch (CompilationException|HydrationException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new HydrationException(['extract' => $e->getMessage()], $e);
        } finally {
            unset(self::$extractStacks[$scopeKey][$objectId]);
            if (isset(self::$extractStacks[$scopeKey]) && self::$extractStacks[$scopeKey] === []) {
                unset(self::$extractStacks[$scopeKey]);
            }
        }
    }

    /**
     * Dynamically extract a runtime value for untyped, mixed, or object-typed properties.
     *
     * @param mixed $value
     * @param non-empty-string|null $dateFormat
     * @return mixed
     * @throws CompilationException
     * @throws HydrationException
     */
    public function extractValue(mixed $value, ?string $dateFormat = null): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format($dateFormat ?? DateTimeInterface::ATOM);
        }

        if (is_object($value)) {
            $ref = new ReflectionClass($value);
            if (!$ref->isInternal()) {
                return $this->extract($value);
            }
        }

        return $value;
    }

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
    public function toJson(object $dto, int $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE): string
    {
        $json = json_encode($this->extract($dto), $flags | JSON_THROW_ON_ERROR);
        if ($json === false) { // @phpstan-ignore-line
            throw new JsonException(json_last_error_msg(), json_last_error());
        }

        return $json;
    }

    /**
     * Pre-compile and cache closures for a DTO class and its nested DTO dependencies.
     *
     * @param class-string $className
     * @throws CompilationException
     */
    public function warmup(string $className): void
    {
        /** @var array<string, true> $visited */
        $visited = [];
        $this->doWarmup($className, $visited);
    }

    /**
     * @param class-string $className
     * @param array<string, true> $visited
     * @throws CompilationException
     */
    private function doWarmup(string $className, array &$visited): void
    {
        $normalizedClass = strtolower(ltrim($className, '\\'));
        if (isset($visited[$normalizedClass])) {
            return;
        }
        $visited[$normalizedClass] = true;

        try {
            $blueprint = $this->extractor->extract($className);
            $this->cache->getOrCompile(
                $className,
                fn(): string => $this->compiler->compile($blueprint),
            );
        } catch (Throwable $e) {
            throw new CompilationException($className, $e->getMessage(), $e);
        }

        foreach ($blueprint->properties as $property) {
            if (!$property->hydratable && $property->ignoreExtract) {
                continue;
            }

            if ($property->collectionOf !== null) {
                $this->doWarmup($property->collectionOf, $visited);
                continue;
            }

            foreach ($property->types as $type) {
                if ($type->isDto() && class_exists($type->name) && !(new ReflectionClass($type->name))->isAbstract()) {
                    $this->doWarmup($type->name, $visited);
                }
            }
        }
    }

    /**
     * @param class-string $className
     * @return CompiledEntry
     * @throws CompilationException
     */
    private function getCompiledEntry(string $className): array
    {
        try {
            return $this->cache->getOrCompile(
                $className,
                function () use ($className): string {
                    $this->extractor->invalidate($className);
                    return $this->compiler->compile($this->extractor->extract($className));
                },
            );
        } catch (Throwable $e) {
            throw new CompilationException($className, $e->getMessage(), $e);
        }
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

use Closure;
use Exception;
use Jentry\Hydrator\Compiler\ClosureCompiler;
use Jentry\Hydrator\Compiler\FileCache;
use Jentry\Hydrator\Exception\CompilationException;
use Jentry\Hydrator\Exception\HydrationException;
use Jentry\Hydrator\Metadata\ReflectionExtractor;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * @phpstan-import-type CompiledEntry from FileCache
 */
final readonly class Hydrator implements HydratorInterface
{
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
            } catch (Exception $e) {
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

        try {
            return ($entry['extractor'])($dto, $this);
        } catch (CompilationException|HydrationException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new HydrationException(['extract' => $e->getMessage()], $e);
        }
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
     * Pre-compile and cache closures for a DTO class.
     *
     * @param class-string $className
     * @throws CompilationException
     */
    public function warmup(string $className): void
    {
        $this->getCompiledEntry($className);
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
                fn(): string => $this->compiler->compile($this->extractor->extract($className)),
            );
        } catch (Throwable $e) {
            throw new CompilationException($className, $e->getMessage(), $e);
        }
    }
}

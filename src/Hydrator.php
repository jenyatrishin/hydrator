<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

use Jentry\Hydrator\Metadata\ReflectionExtractor;
use Jentry\Hydrator\Compiler\{FileCache, ClosureCompiler};
use Jentry\Hydrator\Exception\HydrationException;

final class Hydrator implements HydratorInterface
{
    /**
     * @var FileCache
     */
    private readonly FileCache $cache;

    /**
     * @param HydratorConfig $hydratorConfig
     * @param ReflectionExtractor $extractor
     * @param ClosureCompiler $compiler
     */
    public function __construct(
        private readonly HydratorConfig $hydratorConfig,
        private readonly ReflectionExtractor $extractor = new ReflectionExtractor(),
        private readonly ClosureCompiler $compiler = new ClosureCompiler()
    ) {
        $this->cache = new FileCache(
            $this->hydratorConfig->cacheDir,
            HydratorMode::shouldReload($this->hydratorConfig->mode)
        );
    }

    /**
     * @template T of object
     * @param array<string, mixed> $data
     * @param class-string<T> $className
     * @return T
     * @throws HydrationException
     */
    public function hydrate(array $data, string $className): object
    {
        $entry = $this->getCompiledEntry($className);
        return ($entry['hydrator'])($data, $this); // @phpstan-ignore-line
    }

    /**
     * @template T of object
     * @param T $dto
     * @param array<string, mixed> $changes
     * @return T
     * @throws HydrationException
     */
    public function patch(object $dto, array $changes): object
    {
        $entry = $this->getCompiledEntry($dto::class);
        return ($entry['patcher'])($dto, $changes, $this);// @phpstan-ignore-line
    }

    /**
     * Convert dto to array
     *
     * @template T of object
     * @param T $dto
     * @return array<string, mixed>
     * @throws HydrationException
     */
    public function extract(object $dto): array
    {
        $entry = $this->getCompiledEntry($dto::class);
        return ($entry['extractor'])($dto, $this);// @phpstan-ignore-line
    }

    /**
     * Serialization dto to json string
     *
     * @template T of object
     * @param T $dto
     * @param int $flags
     * @return string
     * @throws HydrationException
     */
    public function toJson(object $dto, int $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE): string
    {
        return json_encode($this->extract($dto), $flags);// @phpstan-ignore-line
    }

    /**
     * @param class-string $className
     * @return array{hydrator: \Closure, patcher: \Closure, extractor: \Closure, compiled_at: int, sources: list<string>}
     * @throws HydrationException
     */
    private function getCompiledEntry(string $className): array
    {
        try {
            return $this->cache->getOrCompile(
                $className,
                fn(): string => $this->compiler->compile($this->extractor->extract($className)),
            );
        } catch (\ReflectionException $e) {
            throw new HydrationException(['get compile entry error' => $e->getMessage()], $e);
        }
    }
}

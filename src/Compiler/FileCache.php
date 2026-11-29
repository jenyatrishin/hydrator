<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Compiler;

use Closure;
use RuntimeException;

final class FileCache
{
    /**
     * @var array<class-string, array{compiled_at: int, sources: list<string>, hydrator: Closure, patcher: Closure, extractor: Closure}>
     */
    private array $loadedEntries = [];

    /**
     * @param string $cacheDir
     * @param bool $autoReload
     * @throws RuntimeException
     */
    public function __construct(
        private readonly string $cacheDir,
        private readonly bool $autoReload = false, // true for dev/test, false for prod
    ) {
        if (!$this->cacheDir) {
            throw new RuntimeException("Empty cache directory parameter");
        }

        if (!is_dir($this->cacheDir) && !mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir)) {
            throw new RuntimeException("Cannot create cache directory: {$this->cacheDir}");
        }
    }

    /**
     * @param class-string $className
     * @param Closure(): string $codeGenerator
     * @return array{hydrator: Closure, patcher: Closure, extractor: Closure, compiled_at: int, sources: list<string>}
     */
    public function getOrCompile(string $className, Closure $codeGenerator): array
    {
        if (isset($this->loadedEntries[$className])) {
            $entry = $this->loadedEntries[$className];
            if (!$this->autoReload || !$this->isExpired($entry['compiled_at'], $entry['sources'])) {
                return $entry;
            }
            unset($this->loadedEntries[$className]);
        }

        $filePath = $this->getFilePath($className);

        if (is_file($filePath)) {
            /** @var array{hydrator: Closure, patcher: Closure, extractor: Closure, compiled_at: int, sources: list<string>} $entry */
            $entry = require $filePath;
            if (!$this->autoReload || !$this->isExpired($entry['compiled_at'], $entry['sources'])) {
                return $this->loadedEntries[$className] = $entry;
            }
        }

        $this->writeAtomically($filePath, $codeGenerator());

        // @phpstan-ignore-next-line
        return $this->loadedEntries[$className] = require $filePath;
    }

    /**
     * @param int $compiledAt
     * @param list<string> $sourceFiles
     *
     * @return bool
     */
    private function isExpired(int $compiledAt, array $sourceFiles): bool
    {
        clearstatcache(false);

        foreach ($sourceFiles as $sourceFile) {
            if (!is_file($sourceFile)) {
                return true;
            }

            $mtime = filemtime($sourceFile);

            if ($mtime === false || $mtime > $compiledAt) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param class-string $className
     * @return string
     */
    private function getFilePath(string $className): string
    {
        $safeName = str_replace('\\', '_', $className);
        $hash = hash('xxh3', $className);
        return "{$this->cacheDir}/{$safeName}_{$hash}.php";
    }

    /**
     * @param string $filePath
     * @param string $code
     * @return void
     * @throws RuntimeException
     */
    private function writeAtomically(string $filePath, string $code): void
    {
        $tmpFile = $filePath . '.' . uniqid('tmp_', true);
        if (file_put_contents($tmpFile, $code, LOCK_EX) === false) {
            throw new RuntimeException("Failed to write cache file: {$tmpFile}");
        }

        rename($tmpFile, $filePath);

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($filePath, true);
        }
        if (function_exists('opcache_compile_file')) {
            @opcache_compile_file($filePath);
        }
    }
}

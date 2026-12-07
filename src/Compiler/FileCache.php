<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Compiler;

use Closure;
use Jentry\Hydrator\Hydrator;
use RuntimeException;
use Throwable;

/**
 * @phpstan-type CompiledEntry array{
 *     compiled_at: int,
 *     sources: list<string>,
 *     hydrator: Closure(array<string, mixed>, Hydrator): object,
 *     patcher: Closure(object, array<string, mixed>, Hydrator): object,
 *     extractor: Closure(object, Hydrator): array<string, mixed>
 * }
 */
final class FileCache
{
    private const string CACHE_VERSION = 'v1';

    private readonly string $cacheDir;

    /**
     * @var array<string, CompiledEntry>
     */
    private array $loadedEntries = [];

    /**
     * @param string $cacheDir
     * @param bool $autoReload
     * @throws RuntimeException
     */
    public function __construct(
        string $cacheDir,
        private readonly bool $autoReload = false, // true for dev/test, false for prod
    ) {
        if (trim($cacheDir) === '') {
            throw new RuntimeException('Empty cache directory parameter');
        }

        $normalizedDir = rtrim($cacheDir, '/\\');
        $this->cacheDir = $normalizedDir !== '' ? $normalizedDir : DIRECTORY_SEPARATOR;

        if (!is_dir($this->cacheDir)) {
            if (is_file($this->cacheDir)) {
                throw new RuntimeException("Cache directory path is an existing file: {$this->cacheDir}");
            }

            if (!@mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir)) {
                throw new RuntimeException("Cannot create cache directory: {$this->cacheDir}");
            }
        }

        if (!is_writable($this->cacheDir)) {
            throw new RuntimeException("Cache directory is not writable: {$this->cacheDir}");
        }
    }

    /**
     * @param class-string $className
     * @param Closure(): string $codeGenerator
     * @return CompiledEntry
     * @throws RuntimeException
     */
    public function getOrCompile(string $className, Closure $codeGenerator): array
    {
        $normalizedClass = strtolower(ltrim($className, '\\'));

        if (isset($this->loadedEntries[$normalizedClass])) {
            $entry = $this->loadedEntries[$normalizedClass];
            if (!$this->autoReload || !$this->isExpired($entry['compiled_at'], $entry['sources'])) {
                return $entry;
            }
            unset($this->loadedEntries[$normalizedClass]);
        }

        $filePath = $this->getFilePath($normalizedClass);

        clearstatcache(true, $filePath);
        if (is_file($filePath)) {
            try {
                $entry = $this->loadEntry($filePath);
            } catch (Throwable) {
                $entry = null;
            }

            if ($entry !== null && (!$this->autoReload || !$this->isExpired($entry['compiled_at'], $entry['sources']))) {
                return $this->loadedEntries[$normalizedClass] = $entry;
            }
        }

        $this->writeAtomically($filePath, $codeGenerator());

        $entry = $this->loadEntry($filePath);
        if ($entry === null) {
            throw new RuntimeException("Compiled cache file returned invalid entry: {$filePath}");
        }

        return $this->loadedEntries[$normalizedClass] = $entry;
    }

    /**
     * @param string $filePath
     * @return CompiledEntry|null
     */
    private function loadEntry(string $filePath): ?array
    {
        $entry = require $filePath;

        if (!is_array($entry)) {
            return null;
        }

        if (
            !isset($entry['compiled_at'], $entry['sources'], $entry['hydrator'], $entry['patcher'], $entry['extractor'])
            || !is_int($entry['compiled_at'])
            || !is_array($entry['sources'])
            || !$entry['hydrator'] instanceof Closure
            || !$entry['patcher'] instanceof Closure
            || !$entry['extractor'] instanceof Closure
        ) {
            return null;
        }

        if (!array_is_list($entry['sources'])) {
            return null;
        }

        $sources = [];
        foreach ($entry['sources'] as $source) {
            if (!is_string($source) || trim($source) === '') {
                return null;
            }
            $sources[] = $source;
        }

        /** @var Closure(array<string, mixed>, Hydrator): object $hydrator */
        $hydrator = $entry['hydrator'];
        /** @var Closure(object, array<string, mixed>, Hydrator): object $patcher */
        $patcher = $entry['patcher'];
        /** @var Closure(object, Hydrator): array<string, mixed> $extractor */
        $extractor = $entry['extractor'];

        return [
            'compiled_at' => $entry['compiled_at'],
            'sources' => $sources,
            'hydrator' => $hydrator,
            'patcher' => $patcher,
            'extractor' => $extractor,
        ];
    }

    /**
     * @param int $compiledAt
     * @param list<string> $sourceFiles
     * @return bool
     */
    private function isExpired(int $compiledAt, array $sourceFiles): bool
    {
        foreach ($sourceFiles as $sourceFile) {
            clearstatcache(true, $sourceFile);

            if (!is_file($sourceFile)) {
                return true;
            }

            $mtime = filemtime($sourceFile);

            if ($mtime === false || $mtime >= $compiledAt) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $className
     * @return string
     */
    private function getFilePath(string $className): string
    {
        $pos = strrpos($className, '\\');
        $shortName = $pos === false ? $className : substr($className, $pos + 1);
        $safePrefix = preg_replace('/[^A-Za-z0-9_]/', '_', $shortName) ?? 'class';
        $safePrefix = strtolower(substr(trim($safePrefix, '_'), 0, 64));

        if ($safePrefix === '') {
            $safePrefix = 'class';
        }

        $hash = hash('xxh3', self::CACHE_VERSION . ':' . PHP_VERSION_ID . ':' . strtolower($className));

        return "{$this->cacheDir}/{$safePrefix}_{$hash}.php";
    }

    /**
     * @param string $filePath
     * @param string $code
     * @return void
     * @throws RuntimeException
     */
    private function writeAtomically(string $filePath, string $code): void
    {
        $tmpFile = $filePath . '.tmp_' . bin2hex(random_bytes(8));

        $written = @file_put_contents($tmpFile, $code);
        if ($written === false || $written !== strlen($code)) {
            @unlink($tmpFile);
            throw new RuntimeException("Failed to write cache file: {$tmpFile}");
        }

        if (!@rename($tmpFile, $filePath)) {
            @unlink($tmpFile);
            throw new RuntimeException("Failed to rename cache file from {$tmpFile} to {$filePath}");
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($filePath, true);
        }
    }
}

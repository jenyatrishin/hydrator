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
 *     source_fingerprints: array<string, string>|null,
 *     hydrator: Closure(array<string, mixed>, Hydrator): object,
 *     patcher: Closure(object, array<string, mixed>, Hydrator): object,
 *     extractor: Closure(object, Hydrator): array<string, mixed>
 * }
 */
final class FileCache
{
    private const string CACHE_VERSION = 'v2';

    private static ?string $compilerFingerprint = null;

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

            if (!@mkdir($this->cacheDir, 0750, true) && !is_dir($this->cacheDir)) {
                throw new RuntimeException("Cannot create cache directory: {$this->cacheDir}");
            }
        }

        clearstatcache(true, $this->cacheDir);
        if (!is_readable($this->cacheDir)) {
            throw new RuntimeException("Cache directory is not readable: {$this->cacheDir}");
        }

        if ($this->autoReload && !is_writable($this->cacheDir)) {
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
            if (!$this->autoReload || !$this->isExpired($entry['compiled_at'], $entry['sources'], $entry['source_fingerprints'])) {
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

            if (
                $entry !== null
                && (!$this->autoReload || !$this->isExpired($entry['compiled_at'], $entry['sources'], $entry['source_fingerprints']))
            ) {
                return $this->loadedEntries[$normalizedClass] = $entry;
            }
        }

        $this->assertCacheDirWritable($className);

        $lockFile = $filePath . '.lock';
        $lockHandle = @fopen($lockFile, 'c');
        if ($lockHandle !== false) {
            @flock($lockHandle, LOCK_EX);
        }

        try {
            clearstatcache(true, $filePath);
            if (is_file($filePath)) {
                try {
                    $entry = $this->loadEntry($filePath);
                } catch (Throwable) {
                    $entry = null;
                }

                if (
                    $entry !== null
                    && (!$this->autoReload || !$this->isExpired($entry['compiled_at'], $entry['sources'], $entry['source_fingerprints']))
                ) {
                    return $this->loadedEntries[$normalizedClass] = $entry;
                }
            }

            $this->writeAtomically($filePath, $codeGenerator());

            $entry = $this->loadEntry($filePath);
            if ($entry === null) {
                throw new RuntimeException("Compiled cache file returned invalid entry: {$filePath}");
            }

            return $this->loadedEntries[$normalizedClass] = $entry;
        } finally {
            if ($lockHandle !== false) {
                @flock($lockHandle, LOCK_UN);
                @fclose($lockHandle);
            }
        }
    }

    /**
     * Remove the cached entry for a single class from memory and disk.
     *
     * @param class-string $className
     * @throws RuntimeException
     */
    public function invalidate(string $className): void
    {
        $normalizedClass = strtolower(ltrim($className, '\\'));
        unset($this->loadedEntries[$normalizedClass]);

        $filePath = $this->getFilePath($normalizedClass);
        clearstatcache(true, $filePath);
        if (!is_file($filePath)) {
            return;
        }

        if (!@unlink($filePath) && is_file($filePath)) {
            throw new RuntimeException("Failed to remove cache file: {$filePath}");
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($filePath, true);
        }
    }

    /**
     * Remove all compiled cache files from memory and disk.
     *
     * @throws RuntimeException
     */
    public function clear(): void
    {
        $this->loadedEntries = [];

        foreach (['/*.php', '/*.lock'] as $pattern) {
            $files = glob($this->cacheDir . $pattern);
            if ($files === false) {
                throw new RuntimeException("Failed to list cache directory: {$this->cacheDir}");
            }

            foreach ($files as $filePath) {
                if (!is_file($filePath)) {
                    continue;
                }

                if (!@unlink($filePath) && is_file($filePath)) {
                    throw new RuntimeException("Failed to remove cache file: {$filePath}");
                }

                if (str_ends_with($filePath, '.php') && function_exists('opcache_invalidate')) {
                    @opcache_invalidate($filePath, true);
                }
            }
        }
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

        $sourceFingerprints = null;
        if (array_key_exists('source_fingerprints', $entry) && $entry['source_fingerprints'] !== null) {
            if (!is_array($entry['source_fingerprints'])) {
                return null;
            }

            $sourceFingerprints = [];
            foreach ($entry['source_fingerprints'] as $path => $fingerprint) {
                if (!is_string($path) || !is_string($fingerprint) || $fingerprint === '') {
                    return null;
                }
                $sourceFingerprints[$path] = $fingerprint;
            }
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
            'source_fingerprints' => $sourceFingerprints,
            'hydrator' => $hydrator,
            'patcher' => $patcher,
            'extractor' => $extractor,
        ];
    }

    /**
     * @param int $compiledAt
     * @param list<string> $sourceFiles
     * @param array<string, string>|null $sourceFingerprints
     * @return bool
     */
    private function isExpired(int $compiledAt, array $sourceFiles, ?array $sourceFingerprints = null): bool
    {
        foreach ($sourceFiles as $sourceFile) {
            clearstatcache(true, $sourceFile);

            if (!is_file($sourceFile)) {
                return true;
            }

            $mtime = filemtime($sourceFile);

            if ($mtime === false || $mtime >= $compiledAt) {
                if ($sourceFingerprints === null || !isset($sourceFingerprints[$sourceFile])) {
                    return true;
                }

                $currentHash = @hash_file('xxh3', $sourceFile);
                if ($currentHash === false || $currentHash !== $sourceFingerprints[$sourceFile]) {
                    return true;
                }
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

        $hash = hash('xxh3', self::getCompilerFingerprint() . ':' . strtolower($className));

        return "{$this->cacheDir}/{$safePrefix}_{$hash}.php";
    }

    private static function getCompilerFingerprint(): string
    {
        if (self::$compilerFingerprint !== null) {
            return self::$compilerFingerprint;
        }

        $files = [
            __FILE__,
            __DIR__ . '/ClosureCompiler.php',
            __DIR__ . '/ClosureCodeExtractor.php',
            dirname(__DIR__) . '/Metadata/ReflectionExtractor.php',
        ];

        $parts = [self::CACHE_VERSION, (string) PHP_VERSION_ID];
        foreach ($files as $file) {
            $fileHash = is_file($file) ? @hash_file('xxh3', $file) : false;
            $parts[] = $fileHash !== false ? $fileHash : $file;
        }

        return self::$compilerFingerprint = hash('xxh3', implode(':', $parts));
    }

    /**
     * @param class-string $className
     * @throws RuntimeException
     */
    private function assertCacheDirWritable(string $className): void
    {
        clearstatcache(true, $this->cacheDir);
        if (!is_writable($this->cacheDir)) {
            throw new RuntimeException(
                sprintf(
                    'Cache miss for "%s" and cache directory "%s" is not writable. Run warmup() during build/deployment or make the cache directory writable.',
                    ltrim($className, '\\'),
                    $this->cacheDir,
                ),
            );
        }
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

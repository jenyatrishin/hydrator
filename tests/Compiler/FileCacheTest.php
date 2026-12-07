<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Compiler;

use Jentry\Hydrator\Compiler\FileCache;
use Jentry\Hydrator\Tests\Fixture\Address;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(FileCache::class)]
final class FileCacheTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/hydrator_filecache_test_' . bin2hex(random_bytes(8));
        mkdir($this->cacheDir);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->cacheDir)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->cacheDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($this->cacheDir);
    }

    public function testRejectsEmptyCacheDir(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Empty cache directory parameter');

        new FileCache('');
    }

    public function testRejectsWhitespaceOnlyCacheDir(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Empty cache directory parameter');

        new FileCache('   ');
    }

    public function testRejectsExistingFileAsCacheDir(): void
    {
        $existingFile = $this->cacheDir . '/not_a_dir';
        file_put_contents($existingFile, 'content');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('existing file');

        new FileCache($existingFile);
    }

    public function testHandlesTrailingSlashInCacheDir(): void
    {
        $cache = new FileCache($this->cacheDir . '/');
        $calls = 0;

        $entry = $cache->getOrCompile(Address::class, function () use (&$calls): string {
            $calls++;
            return $this->makeValidCompiledCode(time() + 10, []);
        });

        self::assertSame(1, $calls);
        self::assertSame([], $entry['sources']);

        $files = glob($this->cacheDir . '/*.php');
        self::assertIsArray($files);
        self::assertCount(1, $files);
    }

    public function testNormalizesLeadingBackslashInClassName(): void
    {
        $cache = new FileCache($this->cacheDir, autoReload: false);
        $calls = 0;

        $first = $cache->getOrCompile(Address::class, function () use (&$calls): string {
            $calls++;
            return $this->makeValidCompiledCode(time(), []);
        });

        $second = $cache->getOrCompile('\\Jentry\\Hydrator\\Tests\\Fixture\\Address', function () use (&$calls): string {
            $calls++;
            return $this->makeValidCompiledCode(time(), []);
        });

        self::assertSame(1, $calls);
        self::assertSame($first, $second);

        $files = glob($this->cacheDir . '/*.php');
        self::assertIsArray($files);
        self::assertCount(1, $files);
    }

    public function testSupportsAnonymousClassNames(): void
    {
        $anonymous = new class {};
        $cache = new FileCache($this->cacheDir, autoReload: false);

        $entry = $cache->getOrCompile($anonymous::class, fn(): string => $this->makeValidCompiledCode(time(), []));

        self::assertSame([], $entry['sources']);

        $files = glob($this->cacheDir . '/*.php');
        self::assertIsArray($files);
        self::assertCount(1, $files);
    }

    public function testRecompilesWhenCachedFileIsCorrupted(): void
    {
        $firstCache = new FileCache($this->cacheDir, autoReload: false);
        $firstCache->getOrCompile(Address::class, fn(): string => $this->makeValidCompiledCode(time(), []));

        $files = glob($this->cacheDir . '/*.php');
        if ($files === false || count($files) !== 1) {
            self::fail('Expected exactly one cache file');
        }

        file_put_contents($files[0], "<?php return 'corrupted';");
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($files[0], true);
        }

        $secondCache = new FileCache($this->cacheDir, autoReload: false);
        $calls = 0;
        $entry = $secondCache->getOrCompile(Address::class, function () use (&$calls): string {
            $calls++;
            return $this->makeValidCompiledCode(time(), []);
        });

        self::assertSame(1, $calls);
        self::assertSame([], $entry['sources']);
    }

    public function testRecompilesWhenCachedFileHasSyntaxError(): void
    {
        $firstCache = new FileCache($this->cacheDir, autoReload: false);
        $firstCache->getOrCompile(Address::class, fn(): string => $this->makeValidCompiledCode(time(), []));

        $files = glob($this->cacheDir . '/*.php');
        if ($files === false || count($files) !== 1) {
            self::fail('Expected exactly one cache file');
        }

        file_put_contents($files[0], '<?php return [');
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($files[0], true);
        }

        $secondCache = new FileCache($this->cacheDir, autoReload: false);
        $calls = 0;
        $entry = $secondCache->getOrCompile(Address::class, function () use (&$calls): string {
            $calls++;
            return $this->makeValidCompiledCode(time(), []);
        });

        self::assertSame(1, $calls);
        self::assertSame([], $entry['sources']);
    }

    public function testThrowsWhenGeneratedCodeReturnsInvalidEntry(): void
    {
        $cache = new FileCache($this->cacheDir, autoReload: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('invalid entry');

        $cache->getOrCompile(Address::class, static fn(): string => '<?php return ["invalid" => true];');
    }

    public function testAutoReloadRecompilesOnSameSecondModificationAndDeletedSource(): void
    {
        $sourceFile = $this->cacheDir . '/source.php';
        $timestamp = time() - 10;
        file_put_contents($sourceFile, '<?php // v1');
        touch($sourceFile, $timestamp);

        $cache = new FileCache($this->cacheDir, autoReload: true);
        $calls = 0;

        // Compiled after source mtime -> cached
        $cache->getOrCompile(Address::class, function () use (&$calls, $sourceFile, $timestamp): string {
            $calls++;
            return $this->makeValidCompiledCode($timestamp + 5, [$sourceFile]);
        });
        $cache->getOrCompile(Address::class, function () use (&$calls, $sourceFile, $timestamp): string {
            $calls++;
            return $this->makeValidCompiledCode($timestamp + 5, [$sourceFile]);
        });
        self::assertSame(1, $calls);

        // Source modified at the exact same second as compiled_at -> must recompile
        touch($sourceFile, $timestamp + 5);
        $cache->getOrCompile(Address::class, function () use (&$calls, $sourceFile, $timestamp): string {
            $calls++;
            return $this->makeValidCompiledCode($timestamp + 10, [$sourceFile]);
        });
        self::assertSame(2, $calls);

        // Source deleted -> must recompile
        unlink($sourceFile);
        $cache->getOrCompile(Address::class, function () use (&$calls, $timestamp): string {
            $calls++;
            return $this->makeValidCompiledCode($timestamp + 15, []);
        });
        self::assertSame(3, $calls);
    }

    public function testProdModeDoesNotRecompileWhenSourceChanges(): void
    {
        $sourceFile = $this->cacheDir . '/source.php';
        $timestamp = time() - 10;
        file_put_contents($sourceFile, '<?php // v1');
        touch($sourceFile, $timestamp);

        $cache = new FileCache($this->cacheDir, autoReload: false);
        $calls = 0;

        $cache->getOrCompile(Address::class, function () use (&$calls, $sourceFile, $timestamp): string {
            $calls++;
            return $this->makeValidCompiledCode($timestamp + 5, [$sourceFile]);
        });

        touch($sourceFile, $timestamp + 100);
        $cache->getOrCompile(Address::class, function () use (&$calls, $sourceFile, $timestamp): string {
            $calls++;
            return $this->makeValidCompiledCode($timestamp + 200, [$sourceFile]);
        });

        self::assertSame(1, $calls);
    }

    public function testNormalizesClassNameCaseInMemoryAndOnDisk(): void
    {
        $firstCache = new FileCache($this->cacheDir, autoReload: false);
        $calls = 0;

        $first = $firstCache->getOrCompile(Address::class, function () use (&$calls): string {
            $calls++;
            return $this->makeValidCompiledCode(time(), []);
        });

        $second = $firstCache->getOrCompile(strtolower(Address::class), function () use (&$calls): string {
            $calls++;
            return $this->makeValidCompiledCode(time(), []);
        });

        self::assertSame(1, $calls);
        self::assertSame($first, $second);

        $secondCache = new FileCache($this->cacheDir, autoReload: false);

        $third = $secondCache->getOrCompile(strtoupper(Address::class), function () use (&$calls): string {
            $calls++;
            return $this->makeValidCompiledCode(time(), []);
        });

        self::assertSame(1, $calls);
        self::assertSame([], $third['sources']);

        $files = glob($this->cacheDir . '/*.php');
        self::assertIsArray($files);
        self::assertCount(1, $files);
    }

    public function testRejectsUnwritableCacheDir(): void
    {
        $readOnlyDir = $this->cacheDir . '/readonly';
        mkdir($readOnlyDir, 0555);

        try {
            clearstatcache(true, $readOnlyDir);
            if (is_writable($readOnlyDir)) {
                self::markTestSkipped('Directory remains writable under current user privileges.');
            }

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIsOrContains('not writable');

            new FileCache($readOnlyDir);
        } finally {
            @chmod($readOnlyDir, 0775);
        }
    }

    public function testRecompilesWhenCachedEntryContainsEmptySourcePath(): void
    {
        $firstCache = new FileCache($this->cacheDir, autoReload: false);
        $firstCache->getOrCompile(Address::class, fn(): string => $this->makeValidCompiledCode(time(), []));

        $files = glob($this->cacheDir . '/*.php');
        if ($files === false || count($files) !== 1) {
            self::fail('Expected exactly one cache file');
        }

        file_put_contents($files[0], $this->makeValidCompiledCode(time(), ['   ']));
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($files[0], true);
        }

        $secondCache = new FileCache($this->cacheDir, autoReload: false);
        $calls = 0;
        $entry = $secondCache->getOrCompile(Address::class, function () use (&$calls): string {
            $calls++;
            return $this->makeValidCompiledCode(time(), []);
        });

        self::assertSame(1, $calls);
        self::assertSame([], $entry['sources']);
    }

    /**
     * @param int $compiledAt
     * @param list<string> $sources
     * @return string
     */
    private function makeValidCompiledCode(int $compiledAt, array $sources): string
    {
        $sourcesExport = var_export($sources, true);

        return <<<PHP
        <?php
        declare(strict_types=1);

        return [
            'compiled_at' => {$compiledAt},
            'sources' => {$sourcesExport},
            'hydrator' => static function (): object { return new \stdClass(); },
            'patcher' => static function (): object { return new \stdClass(); },
            'extractor' => static function (): array { return []; },
        ];
        PHP;
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests;

use Jentry\Hydrator\Compiler\FileCache;
use Jentry\Hydrator\Exception\CompilationException;
use Jentry\Hydrator\Exception\HydrationException;
use Jentry\Hydrator\{Hydrator, HydratorConfig, HydratorMode};
use Jentry\Hydrator\Tests\Fixture\{
    Address,
    AddressType,
    CustomerAddress,
    CustomerName,
    CustomerProfileDto,
    CyclicNodeDto,
    DateTimeInterfaceDto,
    DynamicExtractDto,
    EnumUnionDto,
    FailingCloneDto,
    NonPromotedDto,
    NullablePipelineDto,
    ObjectDefaultDto,
    ParentWithUncompilableNestedDto,
    Priority,
    PrivateCtorFixture,
    ReadonlyComputedDto,
    SelfParentBaseDto,
    TestCustomerDto,
    UncompilableNestedDto,
    UninitializedDto,
    UnionExtractDto,
    UnitStatus,
};
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Hydrator::class)]
class HydratorTest extends TestCase
{
    /**
     * @var string
     */
    private string $cacheDir;

    /**
     * @return void
     * @throws \Random\RandomException
     */
    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/hydrator_test_' . bin2hex(random_bytes(8));
        mkdir($this->cacheDir);
    }

    /**
     * @return void
     */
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

    /**
     * @return void
     */
    public function testEmptyHydratorConfigCacheFolder(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Empty cache directory parameter');
        $config = new HydratorConfig('');
        new Hydrator($config);
    }

    /**
     * @return void
     */
    public function testCreatesNestedCacheDirectoryAutomatically(): void
    {
        $nestedDir = $this->cacheDir . '/nested/cache';
        self::assertDirectoryDoesNotExist($nestedDir);

        $hydrator = new Hydrator(new HydratorConfig($nestedDir));
        $result = $hydrator->hydrate(['first_name' => 'Jane', 'last_name' => 'Doe'], CustomerName::class);

        self::assertDirectoryExists($nestedDir);
        self::assertEquals(new CustomerName(firstName: 'Jane', lastName: 'Doe'), $result);
    }

    /**
     * @param HydratorMode $mode
     * @return void
     */
    #[DataProvider('hydratorModesDataProvider')]
    public function testHydrationInAllModes(HydratorMode $mode): void
    {
        $hydrator = $this->getHydrator($mode);
        $result = $hydrator->hydrate(['first_name' => 'John', 'last_name' => 'Smith'], CustomerName::class);

        self::assertInstanceOf(CustomerName::class, $result);
        self::assertEquals(new CustomerName(firstName: 'John', lastName: 'Smith'), $result);
    }

    /**
     * @return void
     */
    public function testReusesCompiledCacheAcrossInstancesInProdMode(): void
    {
        $firstHydrator = $this->getHydrator(HydratorMode::PROD);
        $firstResult = $firstHydrator->hydrate(['first_name' => 'Alice', 'last_name' => 'Brown'], CustomerName::class);

        $cacheFiles = glob($this->cacheDir . '/*.php');
        if ($cacheFiles === false || count($cacheFiles) !== 1) {
            self::fail('Expected exactly one compiled cache file');
        }

        $cacheFile = $cacheFiles[0];
        $inodeBefore = fileinode($cacheFile);
        self::assertIsInt($inodeBefore);

        $secondHydrator = $this->getHydrator(HydratorMode::PROD);
        $secondResult = $secondHydrator->hydrate(['first_name' => 'Alice', 'last_name' => 'Brown'], CustomerName::class);

        $cacheFilesAfter = glob($this->cacheDir . '/*.php');
        clearstatcache(true, $cacheFile);
        self::assertSame($cacheFiles, $cacheFilesAfter);
        self::assertSame($inodeBefore, fileinode($cacheFile));
        self::assertEquals($firstResult, $secondResult);
    }

    /**
     * @param array<string, mixed> $rawData
     * @param class-string $targetClass
     * @param object $expectedObject
     * @return void
     */
    #[DataProvider('hydrationDataProvider')]
    public function testHydrate(array $rawData, string $targetClass, object $expectedObject): void
    {
        $hydrator = $this->getHydrator();
        $result = $hydrator->hydrate($rawData, $targetClass);
        self::assertInstanceOf($targetClass, $result);
        self::assertEquals($expectedObject, $result);
    }

    /**
     * @return void
     */
    public function testHydrationToEmptyObject(): void
    {
        $hydrator = $this->getHydrator();
        $result = $hydrator->hydrate(['name' => 'Test'], \stdClass::class);
        self::assertInstanceOf(\stdClass::class, $result);
        self::assertEquals(new \stdClass(), $result);
    }

    /**
     * @return void
     */
    public function testHydrationWithSourceAttr(): void
    {
        $hydrator = $this->getHydrator();
        $result = $hydrator->hydrate(['first_name' => 'Test1', 'last_name' => 'Test2'], CustomerName::class);
        self::assertInstanceOf(CustomerName::class, $result);
        self::assertEquals(new CustomerName(firstName: 'Test1', lastName: 'Test2'), $result);
    }

    /**
     * @return void
     */
    public function testHydrationWithPipeline(): void
    {
        $hydrator = $this->getHydrator();
        $result = $hydrator->hydrate(['street' => 'main str', 'city' => 'san carlos'], CustomerAddress::class);
        self::assertInstanceOf(CustomerAddress::class, $result);
        self::assertEquals(new CustomerAddress(street: 'Main str', city: 'San Carlos'), $result);
    }

    /**
     * @return void
     */
    public function testHydrationWithNonPromotedProperties(): void
    {
        $hydrator = $this->getHydrator();

        $withDefaults = $hydrator->hydrate(['id' => 1], NonPromotedDto::class);
        self::assertInstanceOf(NonPromotedDto::class, $withDefaults);
        self::assertSame(1, $withDefaults->id);
        self::assertNull($withDefaults->note);
        self::assertSame('draft', $withDefaults->status);

        $withValues = $hydrator->hydrate(
            ['id' => 2, 'note' => 'Custom note', 'status' => 'published'],
            NonPromotedDto::class
        );
        self::assertInstanceOf(NonPromotedDto::class, $withValues);
        self::assertSame(2, $withValues->id);
        self::assertSame('Custom note', $withValues->note);
        self::assertSame('published', $withValues->status);
    }

    /**
     * @param array<string, mixed> $rawData
     * @param class-string $targetClass
     * @param list<string> $expectedErrorKeys
     * @return void
     */
    #[DataProvider('hydrationFailureDataProvider')]
    public function testHydrationFailure(array $rawData, string $targetClass, array $expectedErrorKeys): void
    {
        $hydrator = $this->getHydrator();

        try {
            $hydrator->hydrate($rawData, $targetClass);
            self::fail('Expected HydrationException to be thrown');
        } catch (HydrationException $e) {
            self::assertSame($expectedErrorKeys, array_keys($e->errors));
        }
    }

    /**
     * @return void
     */
    public function testHydrateNonExistentClassThrowsCompilationException(): void
    {
        $hydrator = $this->getHydrator();

        try {
            // @phpstan-ignore-next-line
            $hydrator->hydrate([], 'Jentry\\Hydrator\\Tests\\Fixture\\NonExistentDto');
            self::fail('Expected CompilationException to be thrown');
        } catch (CompilationException $e) {
            self::assertSame('Jentry\\Hydrator\\Tests\\Fixture\\NonExistentDto', $e->className);
            self::assertInstanceOf(\ReflectionException::class, $e->getPrevious());
        }
    }

    /**
     * @return void
     */
    public function testPatchUpdatesFieldsAndPreservesImmutability(): void
    {
        $hydrator = $this->getHydrator();
        $originalDate = new \DateTimeImmutable('2020-01-01 00:00:00', new \DateTimeZone('UTC'));
        $original = new TestCustomerDto(id: 42, name: 'Alice', createdAt: $originalDate);

        $patched = $hydrator->patch($original, [
            'name' => 'Alicia',
            'created_at' => '2025-06-15T10:20:30+00:00',
        ]);

        self::assertNotSame($original, $patched);
        self::assertSame('Alice', $original->name);
        self::assertEquals($originalDate, $original->createdAt);

        self::assertSame(42, $patched->id);
        self::assertSame('Alicia', $patched->name);
        self::assertEquals(new \DateTimeImmutable('2025-06-15T10:20:30+00:00'), $patched->createdAt);
    }

    /**
     * @return void
     */
    public function testPatchWithEmptyChangesReturnsClone(): void
    {
        $hydrator = $this->getHydrator();
        $original = new CustomerName(firstName: 'Jane', lastName: 'Doe');

        $patched = $hydrator->patch($original, []);

        self::assertNotSame($original, $patched);
        self::assertEquals($original, $patched);
    }

    /**
     * @return void
     */
    public function testPatchIgnoresUnknownKeys(): void
    {
        $hydrator = $this->getHydrator();
        $original = new CustomerName(firstName: 'Jane', lastName: 'Doe');

        $patched = $hydrator->patch($original, ['unknown_key' => 'ignored']);

        self::assertNotSame($original, $patched);
        self::assertEquals($original, $patched);
    }

    /**
     * @return void
     */
    public function testPatchAppliesPipeline(): void
    {
        $hydrator = $this->getHydrator();
        $original = new CustomerAddress(street: 'First str', city: 'Boston');

        $patched = $hydrator->patch($original, [
            'street' => 'second ave',
            'city' => 'san francisco',
        ]);

        self::assertNotSame($original, $patched);
        self::assertEquals(new CustomerAddress(street: 'Second ave', city: 'San Francisco'), $patched);
    }

    /**
     * @return void
     */
    public function testPatchNullableEnumNestedAndCollectionFields(): void
    {
        $hydrator = $this->getHydrator();
        $original = new CustomerProfileDto(
            id: 1,
            name: 'Alice',
            balance: 10.5,
            active: true,
            nickname: 'Ali',
            addressType: AddressType::SHIPPING,
            primaryAddress: new Address(id: 1, street: 'Old Street'),
            addresses: [new Address(id: 1, street: 'Old Street')],
        );

        $patched = $hydrator->patch($original, [
            'balance' => 25,
            'active' => false,
            'nickname' => null,
            'addressType' => 'billing',
            'primary_address' => ['id' => 2, 'street' => 'New Street'],
            'addresses' => [
                ['id' => 3, 'street' => 'Third Street'],
                ['id' => 4, 'street' => 'Fourth Street'],
            ],
        ]);

        self::assertNotSame($original, $patched);
        self::assertSame(25.0, $patched->balance);
        self::assertFalse($patched->active);
        self::assertNull($patched->nickname);
        self::assertSame(AddressType::BILLING, $patched->addressType);
        self::assertEquals(new Address(id: 2, street: 'New Street'), $patched->primaryAddress);
        self::assertEquals(
            [new Address(id: 3, street: 'Third Street'), new Address(id: 4, street: 'Fourth Street')],
            $patched->addresses
        );

        $clearedAddress = $hydrator->patch($patched, ['primary_address' => null]);
        self::assertNull($clearedAddress->primaryAddress);
    }

    /**
     * @param object $dto
     * @param array<string, mixed> $changes
     * @param list<string> $expectedErrorKeys
     * @return void
     */
    #[DataProvider('patchFailureDataProvider')]
    public function testPatchFailure(object $dto, array $changes, array $expectedErrorKeys): void
    {
        $hydrator = $this->getHydrator();

        try {
            $hydrator->patch($dto, $changes);
            self::fail('Expected HydrationException to be thrown');
        } catch (HydrationException $e) {
            self::assertSame($expectedErrorKeys, array_keys($e->errors));
        }
    }

    /**
     * @return void
     */
    public function testExtractBasicDtoWithSourceMappingAndDateTime(): void
    {
        $hydrator = $this->getHydrator();
        $createdAt = new \DateTimeImmutable('2020-01-01 12:30:00', new \DateTimeZone('UTC'));
        $dto = new TestCustomerDto(id: 42, name: 'Alice', createdAt: $createdAt);

        $extracted = $hydrator->extract($dto);

        self::assertSame([
            'id' => 42,
            'name' => 'Alice',
            'created_at' => '2020-01-01T12:30:00+00:00',
        ], $extracted);
    }

    /**
     * @return void
     */
    public function testExtractComplexDtoWithEnumNestedCollectionNormalizeAndIgnore(): void
    {
        $hydrator = $this->getHydrator();
        $dto = new CustomerProfileDto(
            id: 7,
            name: 'Bob',
            balance: 99.5,
            active: true,
            nickname: 'Bobby',
            addressType: AddressType::BILLING,
            primaryAddress: new Address(id: 10, street: 'Main St'),
            addresses: [
                new Address(id: 10, street: 'Main St'),
                new Address(id: 11, street: 'Oak Ave'),
            ],
            secretToken: 'top-secret',
            registeredAt: new \DateTimeImmutable('2024-03-15 08:45:00', new \DateTimeZone('UTC')),
        );

        $extracted = $hydrator->extract($dto);

        self::assertArrayNotHasKey('secret_token', $extracted);
        self::assertSame([
            'id' => 7,
            'name' => 'Bob',
            'balance' => 99.5,
            'active' => true,
            'nickname' => 'Bobby',
            'addressType' => 'billing',
            'primary_address' => ['id' => 10, 'street' => 'Main St'],
            'addresses' => [
                ['id' => 10, 'street' => 'Main St'],
                ['id' => 11, 'street' => 'Oak Ave'],
            ],
            'registered_at' => '2024-03-15',
        ], $extracted);
    }

    /**
     * @return void
     */
    public function testExtractComplexDtoWithNullables(): void
    {
        $hydrator = $this->getHydrator();
        $dto = new CustomerProfileDto(id: 8, name: 'Carol');

        $extracted = $hydrator->extract($dto);

        self::assertArrayNotHasKey('secret_token', $extracted);
        self::assertSame([
            'id' => 8,
            'name' => 'Carol',
            'balance' => 0.0,
            'active' => true,
            'nickname' => null,
            'addressType' => 'shipping',
            'primary_address' => null,
            'addresses' => [],
            'registered_at' => null,
        ], $extracted);
    }

    /**
     * @return void
     */
    public function testExtractEmptyObject(): void
    {
        $hydrator = $this->getHydrator();
        self::assertSame([], $hydrator->extract(new \stdClass()));
    }

    /**
     * @param UnionExtractDto $dto
     * @param array<string, mixed> $expected
     * @return void
     */
    #[DataProvider('unionExtractDataProvider')]
    public function testExtractUnionTypedProperties(UnionExtractDto $dto, array $expected): void
    {
        $hydrator = $this->getHydrator();
        self::assertSame($expected, $hydrator->extract($dto));
    }

    /**
     * @return iterable<string, array{0: UnionExtractDto, 1: array<string, mixed>}>
     */
    public static function unionExtractDataProvider(): iterable
    {
        yield 'complex values in union properties' => [
            new UnionExtractDto(
                id: 1,
                status: AddressType::BILLING,
                scheduledAt: new \DateTimeImmutable('2025-01-15T10:00:00+00:00'),
                formattedDate: new \DateTimeImmutable('2025-01-15T10:00:00+00:00'),
                location: new Address(id: 5, street: 'Elm St'),
                flexible: new Address(id: 6, street: 'Oak St'),
            ),
            [
                'id' => 1,
                'status' => 'billing',
                'scheduledAt' => '2025-01-15T10:00:00+00:00',
                'formattedDate' => '2025-01-15',
                'location' => ['id' => 5, 'street' => 'Elm St'],
                'flexible' => ['id' => 6, 'street' => 'Oak St'],
            ],
        ];

        yield 'scalar fallback values in union properties' => [
            new UnionExtractDto(
                id: 'ext-42',
                status: 'custom-status',
                scheduledAt: 'tbd',
                formattedDate: 'unknown',
                location: 'Remote',
                flexible: 'raw-string',
            ),
            [
                'id' => 'ext-42',
                'status' => 'custom-status',
                'scheduledAt' => 'tbd',
                'formattedDate' => 'unknown',
                'location' => 'Remote',
                'flexible' => 'raw-string',
            ],
        ];

        yield 'null values in nullable union properties' => [
            new UnionExtractDto(id: 2),
            [
                'id' => 2,
                'status' => null,
                'scheduledAt' => null,
                'formattedDate' => null,
                'location' => null,
                'flexible' => null,
            ],
        ];

        yield 'enum variant in multi-complex union' => [
            new UnionExtractDto(
                id: 3,
                flexible: AddressType::SHIPPING,
            ),
            [
                'id' => 3,
                'status' => null,
                'scheduledAt' => null,
                'formattedDate' => null,
                'location' => null,
                'flexible' => 'shipping',
            ],
        ];

        yield 'datetime variant in multi-complex union' => [
            new UnionExtractDto(
                id: 4,
                flexible: new \DateTimeImmutable('2026-03-20T08:30:00+00:00'),
            ),
            [
                'id' => 4,
                'status' => null,
                'scheduledAt' => null,
                'formattedDate' => null,
                'location' => null,
                'flexible' => '2026-03-20T08:30:00+00:00',
            ],
        ];
    }

    /**
     * @return void
     */
    public function testToJsonDefaultFlagsPreservesUnicode(): void
    {
        $hydrator = $this->getHydrator();
        $dto = new CustomerName(firstName: 'Иван', lastName: 'Петров');

        $json = $hydrator->toJson($dto);

        self::assertSame('{"first_name":"Иван","last_name":"Петров"}', $json);
    }

    /**
     * @return void
     */
    public function testToJsonWithCustomFlags(): void
    {
        $hydrator = $this->getHydrator();
        $dto = new CustomerName(firstName: 'Иван', lastName: 'Петров');

        $escapedJson = $hydrator->toJson($dto, JSON_THROW_ON_ERROR);
        self::assertSame('{"first_name":"\u0418\u0432\u0430\u043d","last_name":"\u041f\u0435\u0442\u0440\u043e\u0432"}', $escapedJson);

        $prettyJson = $hydrator->toJson($dto, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        self::assertSame("{\n    \"first_name\": \"Иван\",\n    \"last_name\": \"Петров\"\n}", $prettyJson);
    }

    /**
     * @return void
     */
    public function testToJsonWithComplexDto(): void
    {
        $hydrator = $this->getHydrator();
        $dto = new CustomerProfileDto(
            id: 3,
            name: 'Elena',
            balance: 12.5,
            addressType: AddressType::BILLING,
            primaryAddress: new Address(id: 5, street: 'Pine Rd'),
            secretToken: 'should-not-appear',
            registeredAt: new \DateTimeImmutable('2025-01-20 00:00:00', new \DateTimeZone('UTC')),
        );

        $json = $hydrator->toJson($dto);

        self::assertSame(
            '{"id":3,"name":"Elena","balance":12.5,"active":true,"nickname":null,"addressType":"billing","primary_address":{"id":5,"street":"Pine Rd"},"addresses":[],"registered_at":"2025-01-20"}',
            $json
        );
    }

    /**
     * @return void
     */
    public function testToJsonThrowsJsonExceptionOnUnencodableValue(): void
    {
        $hydrator = $this->getHydrator();
        $dto = new CustomerProfileDto(id: 1, name: 'Broken', balance: NAN);

        $this->expectException(\JsonException::class);
        $hydrator->toJson($dto);
    }

    /**
     * @return void
     */
    public function testToJsonThrowsJsonExceptionEvenWhenFlagsOmitJsonThrowOnError(): void
    {
        $hydrator = $this->getHydrator();
        $dto = new CustomerProfileDto(id: 1, name: 'Broken', balance: NAN);

        $this->expectException(\JsonException::class);
        $hydrator->toJson($dto, JSON_PRETTY_PRINT);
    }

    /**
     * @return void
     */
    public function testWarmupPrecompilesCacheFile(): void
    {
        $hydrator = $this->getHydrator(HydratorMode::PROD);
        $hydrator->warmup(CustomerName::class);

        $cacheFiles = glob($this->cacheDir . '/*.php');
        if ($cacheFiles === false || count($cacheFiles) !== 1) {
            self::fail('Expected exactly one compiled cache file after warmup');
        }

        $inodeBefore = fileinode($cacheFiles[0]);
        self::assertIsInt($inodeBefore);

        $secondHydrator = $this->getHydrator(HydratorMode::PROD);
        $result = $secondHydrator->hydrate(['first_name' => 'Warm', 'last_name' => 'Up'], CustomerName::class);

        clearstatcache(true, $cacheFiles[0]);
        self::assertSame($inodeBefore, fileinode($cacheFiles[0]));
        self::assertEquals(new CustomerName(firstName: 'Warm', lastName: 'Up'), $result);
    }

    /**
     * @return void
     */
    public function testWarmupRecursivelyPrecompilesNestedAndCollectionDtos(): void
    {
        $hydrator = $this->getHydrator(HydratorMode::PROD);
        $hydrator->warmup(CustomerProfileDto::class);

        $cacheFiles = glob($this->cacheDir . '/*.php');
        if ($cacheFiles === false || count($cacheFiles) !== 2) {
            self::fail('Expected two compiled cache files (CustomerProfileDto and Address) after recursive warmup');
        }
        sort($cacheFiles);

        $inodesBefore = [];
        foreach ($cacheFiles as $cacheFile) {
            $inode = fileinode($cacheFile);
            self::assertIsInt($inode);
            $inodesBefore[$cacheFile] = $inode;
        }

        $secondHydrator = $this->getHydrator(HydratorMode::PROD);
        $result = $secondHydrator->hydrate(
            [
                'id' => 1,
                'name' => 'Alice',
                'primary_address' => ['id' => 10, 'street' => 'Main St'],
                'addresses' => [['id' => 11, 'street' => 'Oak Ave']],
            ],
            CustomerProfileDto::class,
        );

        $cacheFilesAfter = glob($this->cacheDir . '/*.php');
        if ($cacheFilesAfter === false) {
            self::fail('Failed to list cache files');
        }
        sort($cacheFilesAfter);

        self::assertSame($cacheFiles, $cacheFilesAfter);
        foreach ($cacheFiles as $cacheFile) {
            clearstatcache(true, $cacheFile);
            self::assertSame($inodesBefore[$cacheFile], fileinode($cacheFile));
        }

        self::assertEquals(
            new CustomerProfileDto(
                id: 1,
                name: 'Alice',
                primaryAddress: new Address(id: 10, street: 'Main St'),
                addresses: [new Address(id: 11, street: 'Oak Ave')],
            ),
            $result,
        );
    }

    /**
     * @return void
     */
    public function testWarmupHandlesSelfReferentialDtoWithoutInfiniteRecursion(): void
    {
        $hydrator = $this->getHydrator(HydratorMode::PROD);
        $hydrator->warmup(SelfParentBaseDto::class);

        $cacheFiles = glob($this->cacheDir . '/*.php');
        if ($cacheFiles === false || count($cacheFiles) !== 1) {
            self::fail('Expected exactly one compiled cache file for self-referential DTO');
        }

        $result = $hydrator->hydrate(
            ['baseSelf' => ['baseSelfOrString' => 'leaf']],
            SelfParentBaseDto::class,
        );

        self::assertEquals(
            new SelfParentBaseDto(baseSelf: new SelfParentBaseDto(baseSelfOrString: 'leaf')),
            $result,
        );
    }

    /**
     * @return void
     */
    public function testWarmupPropagatesNestedCompilationException(): void
    {
        $hydrator = $this->getHydrator(HydratorMode::PROD);

        try {
            $hydrator->warmup(ParentWithUncompilableNestedDto::class);
            self::fail('Expected CompilationException to be thrown for uncompilable nested DTO');
        } catch (CompilationException $e) {
            self::assertSame(UncompilableNestedDto::class, $e->className);
        }
    }

    /**
     * @return void
     */
    public function testProdModeWorksWithPrewarmedReadOnlyCacheDir(): void
    {
        $readOnlyDir = $this->cacheDir . '/prod_readonly';
        mkdir($readOnlyDir, 0775);

        try {
            $builder = new Hydrator(new HydratorConfig($readOnlyDir, HydratorMode::PROD));
            $builder->warmup(CustomerProfileDto::class);

            chmod($readOnlyDir, 0555);
            clearstatcache(true, $readOnlyDir);
            if (is_writable($readOnlyDir)) {
                self::markTestSkipped('Directory remains writable under current user privileges.');
            }

            $runtimeHydrator = new Hydrator(new HydratorConfig($readOnlyDir, HydratorMode::PROD));
            $result = $runtimeHydrator->hydrate(
                [
                    'id' => 5,
                    'name' => 'ReadOnly',
                    'primary_address' => ['id' => 1, 'street' => 'Immutable Way'],
                    'addresses' => [['id' => 2, 'street' => 'Container Blvd']],
                ],
                CustomerProfileDto::class,
            );

            self::assertEquals(
                new CustomerProfileDto(
                    id: 5,
                    name: 'ReadOnly',
                    primaryAddress: new Address(id: 1, street: 'Immutable Way'),
                    addresses: [new Address(id: 2, street: 'Container Blvd')],
                ),
                $result,
            );
        } finally {
            @chmod($readOnlyDir, 0775);
        }
    }

    /**
     * @return void
     */
    public function testProdModeFailsWithActionableErrorOnCacheMissInReadOnlyCacheDir(): void
    {
        $readOnlyDir = $this->cacheDir . '/prod_readonly_miss';
        mkdir($readOnlyDir, 0555);

        try {
            clearstatcache(true, $readOnlyDir);
            if (is_writable($readOnlyDir)) {
                self::markTestSkipped('Directory remains writable under current user privileges.');
            }

            $runtimeHydrator = new Hydrator(new HydratorConfig($readOnlyDir, HydratorMode::PROD));

            try {
                $runtimeHydrator->hydrate(['first_name' => 'Jane', 'last_name' => 'Doe'], CustomerName::class);
                self::fail('Expected CompilationException to be thrown on cache miss in read-only directory');
            } catch (CompilationException $e) {
                self::assertSame(CustomerName::class, $e->className);
                self::assertStringContainsString('not writable', $e->getMessage());
                self::assertStringContainsString('warmup()', $e->getMessage());
            }
        } finally {
            @chmod($readOnlyDir, 0775);
        }
    }

    /**
     * @return void
     */
    public function testAcceptsInjectedFileCache(): void
    {
        $injectedDir = $this->cacheDir . '/injected';
        $sharedCache = new FileCache($injectedDir, autoReload: false);
        $hydrator = new Hydrator(
            new HydratorConfig($this->cacheDir, HydratorMode::PROD),
            cache: $sharedCache,
        );

        $result = $hydrator->hydrate(['first_name' => 'Ada', 'last_name' => 'Lovelace'], CustomerName::class);

        self::assertEquals(new CustomerName(firstName: 'Ada', lastName: 'Lovelace'), $result);
        self::assertSame([], glob($this->cacheDir . '/*.php'));
        $injectedFiles = glob($injectedDir . '/*.php');
        self::assertIsArray($injectedFiles);
        self::assertCount(1, $injectedFiles);
    }

    /**
     * @return void
     */
    public function testHydratorConfigDefaultsToProdMode(): void
    {
        $config = new HydratorConfig($this->cacheDir);

        self::assertSame(HydratorMode::PROD, $config->mode);
    }

    /**
     * @return void
     */
    public function testPatchWorksOnStandardReadonlyDtoWithoutPublicSet(): void
    {
        $hydrator = $this->getHydrator();
        $address = new Address(id: 1, street: 'Old Street');

        $patched = $hydrator->patch($address, ['street' => 'New Street']);

        self::assertNotSame($address, $patched);
        self::assertSame('Old Street', $address->street);
        self::assertSame(1, $patched->id);
        self::assertSame('New Street', $patched->street);
    }

    /**
     * @return void
     */
    public function testPatchPropagatesCloneError(): void
    {
        $hydrator = $this->getHydrator();
        $dto = new FailingCloneDto(name: 'before');

        $this->expectException(\Error::class);
        $this->expectExceptionMessageIsOrContains('Clone failed');

        $hydrator->patch($dto, ['name' => 'after']);
    }

    /**
     * @return void
     */
    public function testHydratePatchAndExtractNonPromotedReadonlyProperties(): void
    {
        $hydrator = $this->getHydrator();

        $dto = $hydrator->hydrate(['id' => 7, 'name' => 'Ada'], ReadonlyComputedDto::class);
        self::assertInstanceOf(ReadonlyComputedDto::class, $dto);
        self::assertSame(7, $dto->id);
        self::assertSame('Ada', $dto->name);
        self::assertSame('7:Ada', $dto->computedLabel);
        self::assertSame('readonly-computed', $dto->kind);

        self::assertSame([
            'computed_label' => '7:Ada',
            'kind' => 'readonly-computed',
            'id' => 7,
            'name' => 'Ada',
        ], $hydrator->extract($dto));

        $patched = $hydrator->patch($dto, ['name' => 'Grace', 'kind' => 'ignored']);
        self::assertSame('Grace', $patched->name);
        self::assertSame('readonly-computed', $patched->kind);
    }

    /**
     * @return void
     */
    public function testExtractPropagatesUninitializedPropertyError(): void
    {
        $hydrator = $this->getHydrator();
        $dto = new UninitializedDto();

        $this->expectException(\Error::class);
        $hydrator->extract($dto);
    }

    /**
     * @return void
     */
    public function testHydratePropagatesNestedCompilationException(): void
    {
        $hydrator = $this->getHydrator();

        try {
            $hydrator->hydrate(['nested' => ['secret' => 'x']], ParentWithUncompilableNestedDto::class);
            self::fail('Expected CompilationException to be thrown for nested DTO');
        } catch (CompilationException $e) {
            self::assertSame(UncompilableNestedDto::class, $e->className);
        }

        try {
            $hydrator->hydrate(['items' => [['secret' => 'x']]], ParentWithUncompilableNestedDto::class);
            self::fail('Expected CompilationException to be thrown for collection item DTO');
        } catch (CompilationException $e) {
            self::assertSame(UncompilableNestedDto::class, $e->className);
        }
    }

    /**
     * @return void
     */
    public function testPatchPropagatesNestedCompilationException(): void
    {
        $hydrator = $this->getHydrator();
        $parent = new ParentWithUncompilableNestedDto();

        try {
            $hydrator->patch($parent, ['nested' => ['secret' => 'x']]);
            self::fail('Expected CompilationException to be thrown');
        } catch (CompilationException $e) {
            self::assertSame(UncompilableNestedDto::class, $e->className);
        }
    }

    /**
     * @return void
     */
    public function testExtractPropagatesNestedCompilationException(): void
    {
        $hydrator = $this->getHydrator();
        $parent = new ParentWithUncompilableNestedDto(nested: new UncompilableNestedDto('x'));

        try {
            $hydrator->extract($parent);
            self::fail('Expected CompilationException to be thrown');
        } catch (CompilationException $e) {
            self::assertSame(UncompilableNestedDto::class, $e->className);
        }
    }

    /**
     * @return void
     */
    public function testNullablePropertyPipelineReturningNullInHydrateAndPatch(): void
    {
        $hydrator = $this->getHydrator();

        $hydratedNull = $hydrator->hydrate(['nickname' => '   '], NullablePipelineDto::class);
        self::assertNull($hydratedNull->nickname);

        $hydratedValue = $hydrator->hydrate(['nickname' => '  Alice  '], NullablePipelineDto::class);
        self::assertSame('Alice', $hydratedValue->nickname);

        $patchedNull = $hydrator->patch($hydratedValue, ['nickname' => '   ']);
        self::assertNull($patchedNull->nickname);
    }

    /**
     * @return void
     */
    public function testDateFormatRejectsInvalidCalendarDateRollover(): void
    {
        $hydrator = $this->getHydrator();

        try {
            $hydrator->hydrate(
                [
                    'occurredAt' => '2025-05-01T12:00:00+00:00',
                    'scheduledOn' => '2025-02-31',
                    'flexibleDate' => '2025-05-03T15:30:00+00:00',
                ],
                DateTimeInterfaceDto::class,
            );
            self::fail('Expected HydrationException to be thrown for rolled-over calendar date');
        } catch (HydrationException $e) {
            self::assertSame(['scheduledOn'], array_keys($e->errors));
        }
    }

    /**
     * @return void
     */
    public function testUnionDateTimeDoesNotCoerceRelativeWordsOrInvalidDates(): void
    {
        $hydrator = $this->getHydrator();

        foreach (['now', 'May', 'EST', '2025-02-31'] as $value) {
            $result = $hydrator->hydrate(
                [
                    'occurredAt' => '2025-05-01T12:00:00+00:00',
                    'scheduledOn' => '2025-05-02',
                    'flexibleDate' => $value,
                ],
                DateTimeInterfaceDto::class,
            );

            self::assertSame($value, $result->flexibleDate);
        }
    }

    /**
     * @return void
     */
    public function testHydrateNonPublicConstructorThrowsCompilationException(): void
    {
        $hydrator = $this->getHydrator();

        try {
            $hydrator->hydrate(['value' => 'test'], PrivateCtorFixture::class);
            self::fail('Expected CompilationException to be thrown');
        } catch (CompilationException $e) {
            self::assertSame(PrivateCtorFixture::class, $e->className);
            self::assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
        }
    }

    /**
     * @return void
     */
    public function testHydrateExtractRoundTrip(): void
    {
        $hydrator = $this->getHydrator();
        $original = new TestCustomerDto(
            id: 'cust-99',
            name: 'Round Trip',
            createdAt: new \DateTimeImmutable('2023-07-04T15:00:00+00:00'),
        );

        $extracted = $hydrator->extract($original);
        $rehydrated = $hydrator->hydrate($extracted, TestCustomerDto::class);

        self::assertEquals($original, $rehydrated);
    }

    /**
     * @return void
     */
    public function testSingleUnformattedDateTimeRejectsCalendarRollover(): void
    {
        $hydrator = $this->getHydrator();

        try {
            $hydrator->hydrate(
                [
                    'occurredAt' => '2025-02-31',
                    'scheduledOn' => '2025-05-02',
                    'flexibleDate' => '2025-05-03T15:30:00+00:00',
                ],
                DateTimeInterfaceDto::class,
            );
            self::fail('Expected HydrationException to be thrown for rolled-over calendar date');
        } catch (HydrationException $e) {
            self::assertSame(['occurredAt'], array_keys($e->errors));
        }
    }

    /**
     * @return void
     */
    public function testHydrateSupportsConstructorObjectDefault(): void
    {
        $hydrator = $this->getHydrator();

        $withDefault = $hydrator->hydrate(['id' => 1], ObjectDefaultDto::class);
        self::assertInstanceOf(ObjectDefaultDto::class, $withDefault);
        self::assertSame(1, $withDefault->id);
        self::assertEquals(new \DateTimeImmutable('2025-01-01T00:00:00+00:00'), $withDefault->createdAt);

        $withOverride = $hydrator->hydrate(
            ['id' => 2, 'createdAt' => '2026-06-15T10:00:00+00:00'],
            ObjectDefaultDto::class,
        );
        self::assertSame(2, $withOverride->id);
        self::assertEquals(new \DateTimeImmutable('2026-06-15T10:00:00+00:00'), $withOverride->createdAt);
    }

    /**
     * @return void
     */
    public function testExtractDetectsCircularReferenceAndAllowsSharedDagReferences(): void
    {
        $hydrator = $this->getHydrator();

        // Shared non-cyclic DAG node referenced twice must succeed
        $leaf = new CyclicNodeDto('leaf');
        $dag = new CyclicNodeDto('root', next: $leaf, sibling: $leaf);
        self::assertSame([
            'name' => 'root',
            'next' => ['name' => 'leaf', 'next' => null, 'sibling' => null],
            'sibling' => ['name' => 'leaf', 'next' => null, 'sibling' => null],
        ], $hydrator->extract($dag));

        // Direct cycle must throw HydrationException instead of overflowing stack
        $a = new CyclicNodeDto('a');
        $b = new CyclicNodeDto('b', next: $a);
        $a->next = $b;

        try {
            $hydrator->extract($a);
            self::fail('Expected HydrationException on circular reference');
        } catch (HydrationException $e) {
            self::assertArrayHasKey('extract', $e->errors);
            self::assertStringContainsString('Circular reference', $e->errors['extract']);
        }
    }

    /**
     * @return void
     */
    public function testExtractHandlesMixedObjectAndUnitEnumProperties(): void
    {
        $hydrator = $this->getHydrator();

        $dto = new DynamicExtractDto(
            payload: new Address(id: 1, street: 'Main St'),
            extra: new \DateTimeImmutable('2025-05-01T12:00:00+00:00'),
            unitStatus: UnitStatus::ARCHIVED,
        );

        self::assertSame([
            'payload' => ['id' => 1, 'street' => 'Main St'],
            'extra' => '2025-05-01T12:00:00+00:00',
            'unitStatus' => 'ARCHIVED',
        ], $hydrator->extract($dto));
    }

    /**
     * @return void
     */
    public function testHydrateMultipleWrapsNonArrayElementTypeErrorInHydrationException(): void
    {
        $hydrator = $this->getHydrator();

        try {
            // @phpstan-ignore-next-line
            iterator_to_array($hydrator->hydrateMultiple([['id' => 1, 'street' => 'Ok'], 'not-an-array'], Address::class));
            self::fail('Expected HydrationException to be thrown for non-array element');
        } catch (HydrationException $e) {
            self::assertSame(['[1].hydrate'], array_keys($e->errors));
        }
    }

    /**
     * @return iterable<string, array{0: HydratorMode}>
     */
    public static function hydratorModesDataProvider(): iterable
    {
        yield 'dev mode' => [HydratorMode::DEV];
        yield 'prod mode' => [HydratorMode::PROD];
        yield 'test mode' => [HydratorMode::TEST];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: class-string, 2: object}>
     */
    public static function hydrationDataProvider(): iterable
    {
        yield 'simple customer dto with int id' => [
            ['id' => 42, 'name' => 'Alice', 'created_at' => new \DateTimeImmutable('2020-01-01 00:00:00')],
            TestCustomerDto::class,
            new TestCustomerDto(id: 42, name: 'Alice', createdAt: new \DateTimeImmutable('2020-01-01 00:00:00')),
        ];

        yield 'customer dto with string union id and iso date string' => [
            ['id' => 'usr-10', 'name' => 'Bob', 'created_at' => '2020-01-01T00:00:00+00:00'],
            TestCustomerDto::class,
            new TestCustomerDto(id: 'usr-10', name: 'Bob', createdAt: new \DateTimeImmutable('2020-01-01T00:00:00+00:00')),
        ];

        yield 'customer dto with unix timestamp date' => [
            ['id' => 11, 'name' => 'Charlie', 'created_at' => 1577836800],
            TestCustomerDto::class,
            new TestCustomerDto(id: 11, name: 'Charlie', createdAt: (new \DateTimeImmutable())->setTimestamp(1577836800)),
        ];

        yield 'profile dto using default values' => [
            ['id' => 1, 'name' => 'Default User'],
            CustomerProfileDto::class,
            new CustomerProfileDto(id: 1, name: 'Default User'),
        ];

        yield 'profile dto with explicit nulls for nullable fields' => [
            [
                'id' => 2,
                'name' => 'Nullable User',
                'nickname' => null,
                'primary_address' => null,
                'secret_token' => null,
                'registered_at' => null,
            ],
            CustomerProfileDto::class,
            new CustomerProfileDto(id: 2, name: 'Nullable User'),
        ];

        yield 'profile dto with enum, float coercion, nested dto, and collection' => [
            [
                'id' => 3,
                'name' => 'Full User',
                'balance' => 150,
                'active' => false,
                'nickname' => 'Full',
                'addressType' => 'billing',
                'primary_address' => ['id' => 10, 'street' => 'Main St'],
                'addresses' => [
                    ['id' => 10, 'street' => 'Main St'],
                    ['id' => 11, 'street' => 'Second St'],
                ],
                'secret_token' => 'xyz',
                'registered_at' => '2024-05-01T00:00:00+00:00',
            ],
            CustomerProfileDto::class,
            new CustomerProfileDto(
                id: 3,
                name: 'Full User',
                balance: 150.0,
                active: false,
                nickname: 'Full',
                addressType: AddressType::BILLING,
                primaryAddress: new Address(id: 10, street: 'Main St'),
                addresses: [
                    new Address(id: 10, street: 'Main St'),
                    new Address(id: 11, street: 'Second St'),
                ],
                secretToken: 'xyz',
                registeredAt: new \DateTimeImmutable('2024-05-01T00:00:00+00:00'),
            ),
        ];

        yield 'profile dto with already instantiated enum and nested dto' => [
            [
                'id' => 4,
                'name' => 'Prebuilt Objects',
                'addressType' => AddressType::BILLING,
                'primary_address' => new Address(id: 20, street: 'Oak St'),
            ],
            CustomerProfileDto::class,
            new CustomerProfileDto(
                id: 4,
                name: 'Prebuilt Objects',
                addressType: AddressType::BILLING,
                primaryAddress: new Address(id: 20, street: 'Oak St'),
            ),
        ];

        yield 'enum union dto falls through mismatched backing types without TypeError' => [
            [
                'stringEnumOrInt' => 123,
                'intEnumOrString' => 'custom',
                'mixedEnums' => 2,
            ],
            EnumUnionDto::class,
            new EnumUnionDto(
                stringEnumOrInt: 123,
                intEnumOrString: 'custom',
                mixedEnums: Priority::HIGH,
                singleIntEnum: Priority::LOW,
            ),
        ];

        yield 'enum union dto hydrates matching string and int backing values' => [
            [
                'stringEnumOrInt' => 'billing',
                'intEnumOrString' => 1,
                'mixedEnums' => 'shipping',
                'singleIntEnum' => 2,
            ],
            EnumUnionDto::class,
            new EnumUnionDto(
                stringEnumOrInt: AddressType::BILLING,
                intEnumOrString: Priority::LOW,
                mixedEnums: AddressType::SHIPPING,
                singleIntEnum: Priority::HIGH,
            ),
        ];

        yield 'datetime interface dto accepts mutable DateTime instances' => [
            [
                'occurredAt' => new \DateTime('2025-05-01T12:00:00+00:00'),
                'scheduledOn' => new \DateTime('2025-05-02 00:00:00', new \DateTimeZone('UTC')),
                'flexibleDate' => new \DateTime('2025-05-03T15:30:00+00:00'),
            ],
            DateTimeInterfaceDto::class,
            new DateTimeInterfaceDto(
                occurredAt: new \DateTime('2025-05-01T12:00:00+00:00'),
                scheduledOn: new \DateTime('2025-05-02 00:00:00', new \DateTimeZone('UTC')),
                flexibleDate: new \DateTime('2025-05-03T15:30:00+00:00'),
            ),
        ];

        yield 'datetime interface dto hydrates date strings into DateTimeImmutable' => [
            [
                'occurredAt' => '2025-05-01T12:00:00+00:00',
                'scheduledOn' => '2025-05-02',
                'flexibleDate' => '2025-05-03T15:30:00+00:00',
            ],
            DateTimeInterfaceDto::class,
            new DateTimeInterfaceDto(
                occurredAt: new \DateTimeImmutable('2025-05-01T12:00:00+00:00'),
                scheduledOn: new \DateTimeImmutable('2025-05-02 00:00:00'),
                flexibleDate: new \DateTimeImmutable('2025-05-03T15:30:00+00:00'),
            ),
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: class-string, 2: list<string>}>
     */
    public static function hydrationFailureDataProvider(): iterable
    {
        yield 'empty data collects all missing required fields' => [
            [],
            TestCustomerDto::class,
            ['id', 'name', 'created_at'],
        ];

        yield 'wrong scalar type for name' => [
            ['id' => 42, 'name' => 1, 'created_at' => new \DateTimeImmutable('2020-01-01 00:00:00')],
            TestCustomerDto::class,
            ['name'],
        ];

        yield 'missing single required field' => [
            ['id' => 42, 'created_at' => new \DateTimeImmutable('2020-01-01 00:00:00')],
            TestCustomerDto::class,
            ['name'],
        ];

        yield 'missing multiple required fields' => [
            ['name' => 'Test'],
            TestCustomerDto::class,
            ['id', 'created_at'],
        ];

        yield 'null for non-nullable field' => [
            ['id' => 42, 'name' => null, 'created_at' => new \DateTimeImmutable('2020-01-01 00:00:00')],
            TestCustomerDto::class,
            ['name'],
        ];

        yield 'empty string for datetime' => [
            ['id' => 42, 'name' => 'Alice', 'created_at' => ''],
            TestCustomerDto::class,
            ['created_at'],
        ];

        yield 'invalid date string for datetime' => [
            ['id' => 42, 'name' => 'Alice', 'created_at' => 'not-a-valid-date'],
            TestCustomerDto::class,
            ['created_at'],
        ];

        yield 'invalid backed enum value' => [
            ['id' => 1, 'name' => 'Alice', 'addressType' => 'unknown'],
            CustomerProfileDto::class,
            ['addressType'],
        ];

        yield 'wrong scalar type for int backed enum' => [
            [
                'stringEnumOrInt' => 1,
                'intEnumOrString' => 'ok',
                'mixedEnums' => 1,
                'singleIntEnum' => '1',
            ],
            EnumUnionDto::class,
            ['singleIntEnum'],
        ];

        yield 'nested dto validation errors preserve field path' => [
            ['id' => 1, 'name' => 'Alice', 'primary_address' => ['id' => 'bad', 'street' => 123]],
            CustomerProfileDto::class,
            ['primary_address.id', 'primary_address.street'],
        ];

        yield 'non-iterable collection value' => [
            ['id' => 1, 'name' => 'Alice', 'addresses' => 'not-an-array'],
            CustomerProfileDto::class,
            ['addresses'],
        ];

        yield 'non-array item in collection' => [
            ['id' => 1, 'name' => 'Alice', 'addresses' => ['not-an-array']],
            CustomerProfileDto::class,
            ['addresses'],
        ];

        yield 'invalid item in collection preserves indexed error path' => [
            [
                'id' => 1,
                'name' => 'Alice',
                'addresses' => [
                    ['id' => 1, 'street' => 'Main St'],
                    ['id' => 'bad'],
                ],
            ],
            CustomerProfileDto::class,
            ['addresses[1].id', 'addresses[1].street'],
        ];
    }

    /**
     * @return iterable<string, array{0: object, 1: array<string, mixed>, 2: list<string>}>
     */
    public static function patchFailureDataProvider(): iterable
    {
        $customer = new TestCustomerDto(
            id: 1,
            name: 'Alice',
            createdAt: new \DateTimeImmutable('2020-01-01 00:00:00', new \DateTimeZone('UTC')),
        );
        $profile = new CustomerProfileDto(id: 1, name: 'Alice');

        yield 'null for non-nullable property' => [
            $customer,
            ['name' => null],
            ['name'],
        ];

        yield 'wrong type for scalar property' => [
            $customer,
            ['name' => 123],
            ['name'],
        ];

        yield 'invalid enum value in patch' => [
            $profile,
            ['addressType' => 'invalid'],
            ['addressType'],
        ];

        yield 'invalid nested dto in patch' => [
            $profile,
            ['primary_address' => ['id' => 'bad']],
            ['primary_address.id', 'primary_address.street'],
        ];

        yield 'invalid collection item in patch' => [
            $profile,
            ['addresses' => [['id' => 'bad', 'street' => 'Oak']]],
            ['addresses[0].id'],
        ];
    }

    private function getHydrator(HydratorMode $mode = HydratorMode::DEV): Hydrator
    {
        $config = new HydratorConfig($this->cacheDir, $mode);
        return new Hydrator($config);
    }
}

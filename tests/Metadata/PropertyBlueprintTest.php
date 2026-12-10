<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Metadata;

use DateTimeInterface;
use InvalidArgumentException;
use Jentry\Hydrator\Metadata\PropertyBlueprint;
use Jentry\Hydrator\Metadata\TypeCandidate;
use Jentry\Hydrator\Tests\Fixture\AbstractDto;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\AddressType;
use Jentry\Hydrator\Tests\Fixture\PrivateCtorFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PropertyBlueprint::class)]
final class PropertyBlueprintTest extends TestCase
{
    public function testValidBlueprintConstruction(): void
    {
        $pipeline = static fn(string $value): string => trim($value);
        $normalize = static fn(string $value): string => strtoupper($value);
        $types = [new TypeCandidate('string', true)];

        $prop = new PropertyBlueprint(
            name: 'userName',
            sourceKey: 'user_name',
            types: $types,
            allowsNull: false,
            hasDefault: true,
            defaultValue: 'guest',
            inConstructor: true,
            pipeline: $pipeline,
            normalize: $normalize,
            dateFormat: 'Y-m-d',
        );

        self::assertSame('userName', $prop->name);
        self::assertSame('user_name', $prop->sourceKey);
        self::assertSame($types, $prop->types);
        self::assertFalse($prop->allowsNull);
        self::assertTrue($prop->hasDefault);
        self::assertSame('guest', $prop->defaultValue);
        self::assertTrue($prop->inConstructor);
        self::assertSame($pipeline, $prop->pipeline);
        self::assertSame($normalize, $prop->normalize);
        self::assertNull($prop->collectionOf);
        self::assertSame('Y-m-d', $prop->dateFormat);
        self::assertFalse($prop->ignoreExtract);
        self::assertTrue($prop->hydratable);
    }

    public function testSupportsNonHydratableBlueprintConstruction(): void
    {
        $prop = new PropertyBlueprint(
            name: 'computed',
            sourceKey: 'computed',
            types: [new TypeCandidate('string', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: false,
            hydratable: false,
        );

        self::assertFalse($prop->hydratable);
        self::assertFalse($prop->ignoreExtract);
    }

    public function testValidCollectionOfConstruction(): void
    {
        $prop = new PropertyBlueprint(
            name: 'addresses',
            sourceKey: 'addresses',
            types: [new TypeCandidate('array', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            collectionOf: Address::class,
        );

        self::assertSame(Address::class, $prop->collectionOf);
    }

    #[DataProvider('invalidPropertyNamesProvider')]
    public function testRejectsInvalidPropertyName(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: $name,
            sourceKey: 'key',
            types: [new TypeCandidate('string', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
        );
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidPropertyNamesProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'whitespace' => ['   '];
        yield 'starts with digit' => ['1abc'];
        yield 'contains hyphen' => ['foo-bar'];
        yield 'contains space' => ['foo bar'];
    }

    public function testRejectsEmptySourceKey(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'name',
            sourceKey: '   ',
            types: [new TypeCandidate('string', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
        );
    }

    public function testRejectsNonListTypes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'name',
            sourceKey: 'name',
            types: ['first' => new TypeCandidate('string', true)], // @phpstan-ignore-line
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
        );
    }

    public function testRejectsNonNullDefaultValueWhenHasDefaultIsFalse(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'name',
            sourceKey: 'name',
            types: [new TypeCandidate('string', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: 'unexpected',
            inConstructor: true,
        );
    }

    public function testRejectsWhitespaceDateFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'createdAt',
            sourceKey: 'created_at',
            types: [],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            dateFormat: '   ',
        );
    }

    public function testRejectsInterfaceCollectionOf(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'items',
            sourceKey: 'items',
            types: [new TypeCandidate('array', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            collectionOf: DateTimeInterface::class,
        );
    }

    public function testRejectsEnumCollectionOf(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'items',
            sourceKey: 'items',
            types: [new TypeCandidate('array', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            collectionOf: AddressType::class,
        );
    }

    public function testRejectsAbstractCollectionOf(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'items',
            sourceKey: 'items',
            types: [new TypeCandidate('array', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            collectionOf: AbstractDto::class,
        );
    }

    public function testRejectsNonPublicConstructorCollectionOf(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'items',
            sourceKey: 'items',
            types: [new TypeCandidate('array', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            collectionOf: PrivateCtorFixture::class,
        );
    }

    public function testRejectsNormalizeWithIgnoreExtract(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'secret',
            sourceKey: 'secret',
            types: [new TypeCandidate('string', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            normalize: static fn(string $value): string => $value,
            ignoreExtract: true,
        );
    }

    public function testRejectsCollectionOfWithDateFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PropertyBlueprint(
            name: 'items',
            sourceKey: 'items',
            types: [new TypeCandidate('array', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            collectionOf: Address::class,
            dateFormat: 'Y-m-d',
        );
    }

    public function testRejectsCollectionOfOnIncompatiblePropertyType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('accept array or iterable');

        new PropertyBlueprint(
            name: 'items',
            sourceKey: 'items',
            types: [new TypeCandidate('string', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            collectionOf: Address::class,
        );
    }

    public function testAllowsCollectionOfOnUntypedOrIterableProperty(): void
    {
        $untyped = new PropertyBlueprint(
            name: 'items',
            sourceKey: 'items',
            types: [],
            allowsNull: true,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            collectionOf: Address::class,
        );

        $iterable = new PropertyBlueprint(
            name: 'otherItems',
            sourceKey: 'otherItems',
            types: [new TypeCandidate('iterable', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            collectionOf: Address::class,
        );

        self::assertSame(Address::class, $untyped->collectionOf);
        self::assertSame(Address::class, $iterable->collectionOf);
    }
}

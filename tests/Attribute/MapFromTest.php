<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Attribute;

use DateTimeInterface;
use InvalidArgumentException;
use Jentry\Hydrator\Attribute\MapFrom;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\AddressType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MapFrom::class)]
final class MapFromTest extends TestCase
{
    public function testDefaults(): void
    {
        $attr = new MapFrom();

        self::assertNull($attr->source);
        self::assertNull($attr->pipeline);
        self::assertNull($attr->normalize);
        self::assertNull($attr->collectionOf);
        self::assertFalse($attr->ignoreExtract);
        self::assertNull($attr->dateFormat);
    }

    public function testValidConfiguration(): void
    {
        $pipeline = static function (string $value): string {
            return trim($value);
        };
        $normalize = static function (string $value): string {
            return strtoupper($value);
        };

        $attr = new MapFrom(
            source: 'user_name',
            pipeline: $pipeline,
            normalize: $normalize,
            dateFormat: 'Y-m-d',
        );

        self::assertSame('user_name', $attr->source);
        self::assertSame($pipeline, $attr->pipeline);
        self::assertSame($normalize, $attr->normalize);
        self::assertNull($attr->collectionOf);
        self::assertFalse($attr->ignoreExtract);
        self::assertSame('Y-m-d', $attr->dateFormat);
    }

    public function testValidCollectionOfConfiguration(): void
    {
        $attr = new MapFrom(
            source: 'addresses',
            collectionOf: Address::class,
        );

        self::assertSame('addresses', $attr->source);
        self::assertSame(Address::class, $attr->collectionOf);
    }

    public function testRejectsEmptySource(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore-next-line
        new MapFrom(source: '');
    }

    public function testRejectsWhitespaceOnlySource(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MapFrom(source: '   ');
    }

    public function testRejectsEmptyDateFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore-next-line
        new MapFrom(dateFormat: '');
    }

    public function testRejectsWhitespaceOnlyDateFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MapFrom(dateFormat: '   ');
    }

    public function testRejectsEmptyCollectionOf(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore-next-line
        new MapFrom(collectionOf: '');
    }

    public function testRejectsNonExistentCollectionOfClass(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore-next-line
        new MapFrom(collectionOf: 'Jentry\\Hydrator\\Tests\\Fixture\\NonExistentDto');
    }

    public function testRejectsInterfaceInCollectionOf(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MapFrom(collectionOf: DateTimeInterface::class);
    }

    public function testRejectsEnumInCollectionOf(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MapFrom(collectionOf: AddressType::class);
    }

    public function testRejectsNormalizeWithIgnoreExtract(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MapFrom(
            normalize: static function (string $value): string {
                return $value;// @phpstan-ignore-line
            },
            ignoreExtract: true,
        );
    }

    public function testRejectsCollectionOfWithDateFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MapFrom(
            collectionOf: Address::class,
            dateFormat: 'Y-m-d',
        );
    }
}

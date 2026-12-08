<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Metadata;

use DateTimeInterface;
use InvalidArgumentException;
use Jentry\Hydrator\Metadata\ClassBlueprint;
use Jentry\Hydrator\Metadata\PropertyBlueprint;
use Jentry\Hydrator\Metadata\TypeCandidate;
use Jentry\Hydrator\Tests\Fixture\AbstractDto;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\AddressType;
use Jentry\Hydrator\Tests\Fixture\PrivateCtorFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClassBlueprint::class)]
final class ClassBlueprintTest extends TestCase
{
    public function testValidBlueprintConstruction(): void
    {
        $idProp = $this->makeProperty('id', 'id');
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: ['id' => $idProp],
            sourceFiles: [__FILE__],
        );

        self::assertSame(Address::class, $blueprint->className);
        self::assertSame(['id' => $idProp], $blueprint->properties);
        self::assertSame([__FILE__], $blueprint->sourceFiles);
    }

    public function testAllowsDuplicateSourceKeyWhenOneIsIgnoredOnExtract(): void
    {
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'street' => $this->makeProperty('street', 'addr'),
                'streetCopy' => $this->makeProperty('streetCopy', 'addr', ignoreExtract: true),
            ],
        );

        self::assertCount(2, $blueprint->properties);
    }

    public function testRejectsEmptyClassName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore-next-line
        new ClassBlueprint('', []);
    }

    public function testRejectsNonExistentClassName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore-next-line
        new ClassBlueprint('Jentry\\Hydrator\\Tests\\Fixture\\NonExistentDto', []);
    }

    public function testRejectsInterfaceClassName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClassBlueprint(DateTimeInterface::class, []);
    }

    public function testRejectsEnumClassName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClassBlueprint(AddressType::class, []);
    }

    public function testRejectsDuplicateExtractSourceKeys(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Duplicate extract source key "addr"');

        new ClassBlueprint(
            className: Address::class,
            properties: [
                'street' => $this->makeProperty('street', 'addr'),
                'streetCopy' => $this->makeProperty('streetCopy', 'addr'),
            ],
        );
    }

    public function testRejectsEmptySourceFilePath(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore-next-line
        new ClassBlueprint(Address::class, [], ['']);
    }

    public function testRejectsWhitespaceOnlySourceFilePath(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClassBlueprint(Address::class, [], ['   ']);
    }

    public function testRejectsAssociativeSourceFiles(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('ClassBlueprint::$sourceFiles must be a list of file paths.');

        // @phpstan-ignore-next-line
        new ClassBlueprint(Address::class, [], ['main' => __FILE__]);
    }

    public function testNormalizesLeadingBackslashInClassName(): void
    {
        $blueprint = new ClassBlueprint('\\Jentry\\Hydrator\\Tests\\Fixture\\Address', []);

        self::assertSame(Address::class, $blueprint->className);
    }

    public function testRejectsAbstractClassName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('cannot be an abstract class');

        new ClassBlueprint(AbstractDto::class, []);
    }

    public function testRejectsClassWithNonPublicConstructor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('must have a public constructor');

        new ClassBlueprint(PrivateCtorFixture::class, []);
    }

    public function testRejectsMismatchedPropertyKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('must match PropertyBlueprint::$name');

        new ClassBlueprint(
            className: Address::class,
            properties: [
                'wrongKey' => $this->makeProperty('street', 'street'),
            ],
        );
    }

    public function testRejectsNonSequentialIntegerSourceFiles(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('ClassBlueprint::$sourceFiles must be a list of file paths.');

        // @phpstan-ignore-next-line
        new ClassBlueprint(Address::class, [], [1 => __FILE__]);
    }

    private function makeProperty(string $name, string $sourceKey, bool $ignoreExtract = false): PropertyBlueprint
    {
        return new PropertyBlueprint(
            name: $name,
            sourceKey: $sourceKey,
            types: [new TypeCandidate('string', true)],
            allowsNull: false,
            hasDefault: false,
            defaultValue: null,
            inConstructor: true,
            ignoreExtract: $ignoreExtract,
        );
    }
}

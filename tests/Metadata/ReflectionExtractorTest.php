<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Metadata;

use Countable;
use InvalidArgumentException;
use Jentry\Hydrator\Metadata\ReflectionExtractor;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\InnerNestedTrait;
use Jentry\Hydrator\Tests\Fixture\NestedTraitDto;
use Jentry\Hydrator\Tests\Fixture\OuterNestedTrait;
use Jentry\Hydrator\Tests\Fixture\PrivateCtorFixture;
use Jentry\Hydrator\Tests\Fixture\SelfParentBaseDto;
use Jentry\Hydrator\Tests\Fixture\SelfParentChildDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Stringable;

#[CoversClass(ReflectionExtractor::class)]
final class ReflectionExtractorTest extends TestCase
{
    public function testResolvesSelfTypeOnClass(): void
    {
        $extractor = new ReflectionExtractor();
        $blueprint = $extractor->extract(SelfParentBaseDto::class);

        self::assertArrayHasKey('baseSelf', $blueprint->properties);
        $baseSelf = $blueprint->properties['baseSelf'];
        self::assertCount(1, $baseSelf->types);
        self::assertSame(SelfParentBaseDto::class, $baseSelf->types[0]->name);
        self::assertFalse($baseSelf->types[0]->isBuiltin);
        self::assertTrue($baseSelf->types[0]->isDto());

        self::assertArrayHasKey('baseSelfOrString', $blueprint->properties);
        $baseSelfOrString = $blueprint->properties['baseSelfOrString'];
        self::assertCount(2, $baseSelfOrString->types);
        self::assertSame(SelfParentBaseDto::class, $baseSelfOrString->types[0]->name);
        self::assertTrue($baseSelfOrString->types[0]->isDto());
        self::assertSame('string', $baseSelfOrString->types[1]->name);
    }

    public function testResolvesInheritedSelfAndParentTypesOnSubclass(): void
    {
        $extractor = new ReflectionExtractor();
        $blueprint = $extractor->extract(SelfParentChildDto::class);

        self::assertArrayHasKey('baseSelf', $blueprint->properties);
        $inheritedSelf = $blueprint->properties['baseSelf'];
        self::assertCount(1, $inheritedSelf->types);
        self::assertSame(SelfParentBaseDto::class, $inheritedSelf->types[0]->name);
        self::assertTrue($inheritedSelf->types[0]->isDto());

        self::assertArrayHasKey('childSelf', $blueprint->properties);
        $childSelf = $blueprint->properties['childSelf'];
        self::assertCount(1, $childSelf->types);
        self::assertSame(SelfParentChildDto::class, $childSelf->types[0]->name);
        self::assertTrue($childSelf->types[0]->isDto());

        self::assertArrayHasKey('parentRef', $blueprint->properties);
        $parentRef = $blueprint->properties['parentRef'];
        self::assertCount(1, $parentRef->types);
        self::assertSame(SelfParentBaseDto::class, $parentRef->types[0]->name);
        self::assertTrue($parentRef->types[0]->isDto());

        self::assertArrayHasKey('parentOrString', $blueprint->properties);
        $parentOrString = $blueprint->properties['parentOrString'];
        self::assertCount(2, $parentOrString->types);
        self::assertSame(SelfParentBaseDto::class, $parentOrString->types[0]->name);
        self::assertTrue($parentOrString->types[0]->isDto());
        self::assertSame('string', $parentOrString->types[1]->name);
    }

    public function testRejectsStandaloneIntersectionType(): void
    {
        $dto = new class {
            public Countable&Stringable $value;
        };

        $extractor = new ReflectionExtractor();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Intersection types are not supported');

        $extractor->extract($dto::class);
    }

    public function testRejectsDnfUnionContainingIntersectionType(): void
    {
        $dto = new class {
            public (Countable&Stringable)|string $value = '';
        };

        $extractor = new ReflectionExtractor();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Intersection types are not supported');

        $extractor->extract($dto::class);
    }

    public function testCollectsNestedTraitSourceFiles(): void
    {
        $extractor = new ReflectionExtractor();
        $blueprint = $extractor->extract(NestedTraitDto::class);

        $dtoFile = (new ReflectionClass(NestedTraitDto::class))->getFileName();
        $outerTraitFile = (new ReflectionClass(OuterNestedTrait::class))->getFileName();
        $innerTraitFile = (new ReflectionClass(InnerNestedTrait::class))->getFileName();

        self::assertIsString($dtoFile);
        self::assertIsString($outerTraitFile);
        self::assertIsString($innerTraitFile);
        self::assertContains($dtoFile, $blueprint->sourceFiles);
        self::assertContains($outerTraitFile, $blueprint->sourceFiles);
        self::assertContains($innerTraitFile, $blueprint->sourceFiles);
    }

    public function testDoesNotLeakPropertyDefaultWhenConstructorParamHasNoDefault(): void
    {
        $dto = new class ('initial') {
            public string $label = 'fallback';
            public string $nonPromoted = 'default';

            public function __construct(string $label)
            {
                $this->label = $label;
            }
        };

        $extractor = new ReflectionExtractor();
        $blueprint = $extractor->extract($dto::class);

        self::assertArrayHasKey('label', $blueprint->properties);
        self::assertFalse($blueprint->properties['label']->hasDefault);
        self::assertNull($blueprint->properties['label']->defaultValue);

        self::assertArrayHasKey('nonPromoted', $blueprint->properties);
        self::assertTrue($blueprint->properties['nonPromoted']->hasDefault);
        self::assertSame('default', $blueprint->properties['nonPromoted']->defaultValue);
    }

    public function testSkipsVirtualHookedAndNonPromotedAsymmetricVisibilityProperties(): void
    {
        $dto = new class ('Ada', 'Lovelace') {
            public private(set) string $privateSetNonPromoted = 'internal';
            public protected(set) string $protectedSetNonPromoted = 'protected';
            public string $writableNonPromoted = 'ok';
            public string $fullName {
                get => $this->firstName . ' ' . $this->lastName;
            }

            public function __construct(
                public private(set) string $firstName,
                public protected(set) string $lastName,
            ) {}
        };

        $extractor = new ReflectionExtractor();
        $blueprint = $extractor->extract($dto::class);

        self::assertArrayHasKey('firstName', $blueprint->properties);
        self::assertArrayHasKey('lastName', $blueprint->properties);
        self::assertArrayHasKey('writableNonPromoted', $blueprint->properties);
        self::assertArrayNotHasKey('privateSetNonPromoted', $blueprint->properties);
        self::assertArrayNotHasKey('protectedSetNonPromoted', $blueprint->properties);
        self::assertArrayNotHasKey('fullName', $blueprint->properties);
    }

    public function testNormalizesLeadingBackslashInMemoryCache(): void
    {
        $extractor = new ReflectionExtractor();
        $first = $extractor->extract(Address::class);
        $second = $extractor->extract('\\Jentry\\Hydrator\\Tests\\Fixture\\Address');

        self::assertSame($first, $second);
        self::assertSame(Address::class, $second->className);
    }

    public function testRejectsRequiredConstructorParamWithoutPublicProperty(): void
    {
        $dto = new class (1, 'secret') {
            public function __construct(
                public int $id,
                private string $secret,
            ) {}

            public function getSecret(): string
            {
                return $this->secret;
            }
        };

        $extractor = new ReflectionExtractor();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Required constructor parameter "$secret"');

        $extractor->extract($dto::class);
    }

    public function testAllowsOptionalConstructorParamWithoutPublicProperty(): void
    {
        $dto = new class (1) {
            public function __construct(
                public int $id,
                private string $secret = 'default',
            ) {}

            public function getSecret(): string
            {
                return $this->secret;
            }
        };

        $extractor = new ReflectionExtractor();
        $blueprint = $extractor->extract($dto::class);

        self::assertArrayHasKey('id', $blueprint->properties);
        self::assertTrue($blueprint->properties['id']->inConstructor);
        self::assertArrayNotHasKey('secret', $blueprint->properties);
    }

    public function testRejectsClassWithNonPublicConstructor(): void
    {
        $extractor = new ReflectionExtractor();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('must have a public constructor');

        $extractor->extract(PrivateCtorFixture::class);
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Metadata;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Jentry\Hydrator\Metadata\TypeCandidate;
use Jentry\Hydrator\Tests\Fixture\AbstractDto;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\AddressType;
use Jentry\Hydrator\Tests\Fixture\PrivateCtorFixture;
use Jentry\Hydrator\Tests\Fixture\UnitStatus;

#[CoversClass(TypeCandidate::class)]
class TypeCandidateTest extends TestCase
{
    /**
     * @param string $typeName
     * @param bool $isBuiltIn
     * @param bool $isEnum
     * @param bool $isDto
     * @param int $priority
     * @return void
     */
    #[DataProvider('correctTypesDataProvider')]
    public function testExtractTypes(
        string $typeName,
        bool $isBuiltIn,
        bool $isEnum,
        bool $isDto,
        int $priority
    ): void {
        $typeCandidate = new TypeCandidate($typeName, $isBuiltIn);

        $this->assertSame($typeName, $typeCandidate->name);
        $this->assertSame($isBuiltIn, $typeCandidate->isBuiltin);
        $this->assertSame($isEnum, $typeCandidate->isEnum());
        $this->assertSame($isDto, $typeCandidate->isDto());
        $this->assertSame($priority, $typeCandidate->priority());
    }

    /**
     * @param string $typeName
     * @param bool $isBuiltIn
     * @return void
     */
    #[DataProvider('incorrectTypesDataProvider')]
    public function testFailedExtractTypes(
        string $typeName,
        bool $isBuiltIn,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        new TypeCandidate($typeName, $isBuiltIn);
    }

    /**
     * @return iterable<string, array<int, mixed>>
     */
    public static function correctTypesDataProvider(): iterable
    {
        yield 'string type' => ['string', true, false, false, 60];

        yield 'int type' => ['int', true, false, false, 40];

        yield 'enum type' => [AddressType::class, false, true, false, 10];

        yield 'unit enum type' => [UnitStatus::class, false, false, false, 70];

        yield 'dto type' => [Address::class, false, false, true, 30];

        yield 'abstract class is not dto' => [AbstractDto::class, false, false, false, 70];

        yield 'private ctor class is not dto' => [PrivateCtorFixture::class, false, false, false, 70];

        yield 'internal stdClass is not dto' => [\stdClass::class, false, false, false, 70];

        yield 'internal DateTimeZone is not dto' => [\DateTimeZone::class, false, false, false, 70];
    }

    /**
     * @return iterable<string, array<int, mixed>>
     */
    public static function incorrectTypesDataProvider(): iterable
    {
        yield 'builtin string marked non-builtin' => ['string', false];
        yield 'uppercase builtin marked non-builtin' => ['STRING', false];
        yield 'class name marked builtin' => [Address::class, true];
        yield 'unknown type marked builtin' => ['custom_type', true];
        yield 'empty type name builtin' => ['', true];
        yield 'empty type name non-builtin' => ['', false];
        yield 'whitespace type name' => ['   ', false];
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Metadata;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Jentry\Hydrator\Metadata\TypeCandidate;
use Jentry\Hydrator\Tests\Fixture\AddressType;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Exception\HydrationException;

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
        $this->expectException(HydrationException::class);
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

        yield 'dto type' => [Address::class, false, false, true, 30];
    }

    /**
     * @return iterable<string, array<int, mixed>>
     */
    public static function incorrectTypesDataProvider(): iterable
    {
        yield 'incorrect string type' => ['string', false];
    }
}

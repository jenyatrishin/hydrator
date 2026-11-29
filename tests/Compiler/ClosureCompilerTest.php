<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Compiler;

use DateTimeImmutable;
use DateTimeInterface;
use Jentry\Hydrator\Compiler\ClosureCompiler;
use Jentry\Hydrator\Metadata\ClassBlueprint;
use Jentry\Hydrator\Metadata\PropertyBlueprint;
use Jentry\Hydrator\Metadata\TypeCandidate;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\AddressType;
use Jentry\Hydrator\Tests\Fixture\DateTimeInterfaceDto;
use Jentry\Hydrator\Tests\Fixture\EnumUnionDto;
use Jentry\Hydrator\Tests\Fixture\Priority;
use Jentry\Hydrator\Tests\Fixture\UnionExtractDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClosureCompiler::class)]
final class ClosureCompilerTest extends TestCase
{
    public function testCompileExtractForBuiltinOnlyUnionUsesDirectPropertyAccess(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: UnionExtractDto::class,
            properties: [
                'id' => new PropertyBlueprint(
                    name: 'id',
                    sourceKey: 'id',
                    types: [
                        new TypeCandidate('int', true),
                        new TypeCandidate('string', true),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    isPromoted: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString("'id' => \$dto->id,", $code);
        self::assertStringNotContainsString('match (true)', $code);
    }

    public function testCompileExtractForComplexUnionEmitsRuntimeInstanceofMatch(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: UnionExtractDto::class,
            properties: [
                'status' => new PropertyBlueprint(
                    name: 'status',
                    sourceKey: 'status',
                    types: [
                        new TypeCandidate('string', true),
                        new TypeCandidate(AddressType::class, false),
                    ],
                    allowsNull: true,
                    hasDefault: true,
                    defaultValue: null,
                    isPromoted: true,
                ),
                'formattedDate' => new PropertyBlueprint(
                    name: 'formattedDate',
                    sourceKey: 'formatted_date',
                    types: [
                        new TypeCandidate(DateTimeImmutable::class, false),
                        new TypeCandidate('string', true),
                    ],
                    allowsNull: true,
                    hasDefault: true,
                    defaultValue: null,
                    isPromoted: true,
                    dateFormat: 'Y-m-d',
                ),
                'flexible' => new PropertyBlueprint(
                    name: 'flexible',
                    sourceKey: 'flexible',
                    types: [
                        new TypeCandidate('string', true),
                        new TypeCandidate(Address::class, false),
                        new TypeCandidate(DateTimeImmutable::class, false),
                        new TypeCandidate(AddressType::class, false),
                    ],
                    allowsNull: true,
                    hasDefault: true,
                    defaultValue: null,
                    isPromoted: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString(
            "'status' => match (true) {\n"
            . "                \$dto->status instanceof \\Jentry\\Hydrator\\Tests\\Fixture\\AddressType => \$dto->status->value,\n"
            . "                default => \$dto->status,\n"
            . "            },",
            $code,
        );

        self::assertStringContainsString(
            "'formatted_date' => match (true) {\n"
            . "                \$dto->formattedDate instanceof \\DateTimeImmutable => \$dto->formattedDate->format('Y-m-d'),\n"
            . "                default => \$dto->formattedDate,\n"
            . "            },",
            $code,
        );

        self::assertStringContainsString(
            "'flexible' => match (true) {\n"
            . "                \$dto->flexible instanceof \\Jentry\\Hydrator\\Tests\\Fixture\\AddressType => \$dto->flexible->value,\n"
            . "                \$dto->flexible instanceof \\DateTimeImmutable => \$dto->flexible->format(\\DateTimeInterface::ATOM),\n"
            . "                \$dto->flexible instanceof \\Jentry\\Hydrator\\Tests\\Fixture\\Address => \$hydrator->extract(\$dto->flexible),\n"
            . "                default => \$dto->flexible,\n"
            . "            },",
            $code,
        );
    }

    public function testCompileEnumUsesExactBackingTypeCheck(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: EnumUnionDto::class,
            properties: [
                'stringEnumOrInt' => new PropertyBlueprint(
                    name: 'stringEnumOrInt',
                    sourceKey: 'stringEnumOrInt',
                    types: [
                        new TypeCandidate(AddressType::class, false),
                        new TypeCandidate('int', true),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    isPromoted: true,
                ),
                'intEnumOrString' => new PropertyBlueprint(
                    name: 'intEnumOrString',
                    sourceKey: 'intEnumOrString',
                    types: [
                        new TypeCandidate(Priority::class, false),
                        new TypeCandidate('string', true),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    isPromoted: true,
                ),
                'singleIntEnum' => new PropertyBlueprint(
                    name: 'singleIntEnum',
                    sourceKey: 'singleIntEnum',
                    types: [
                        new TypeCandidate(Priority::class, false),
                    ],
                    allowsNull: false,
                    hasDefault: true,
                    defaultValue: Priority::LOW,
                    isPromoted: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString(
            'elseif (!$matched_stringEnumOrInt && \is_string($val) && (null !== ($enumVal = \Jentry\Hydrator\Tests\Fixture\AddressType::tryFrom($val))))',
            $code,
        );
        self::assertStringContainsString(
            'elseif (!$matched_intEnumOrString && \is_int($val) && (null !== ($enumVal = \Jentry\Hydrator\Tests\Fixture\Priority::tryFrom($val))))',
            $code,
        );
        self::assertStringContainsString(
            "elseif (\\is_int(\$val)) {\n                    \$v_singleIntEnum = \\Jentry\\Hydrator\\Tests\\Fixture\\Priority::from(\$val);\n                } else {\n                    throw new \\TypeError('Enum \\Jentry\\Hydrator\\Tests\\Fixture\\Priority expects int, got ' . \\get_debug_type(\$val));",
            $code,
        );
    }

    public function testCompileDateTimeInterfaceChecksDeclaredInterfaceAndInstantiatesImmutable(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: DateTimeInterfaceDto::class,
            properties: [
                'occurredAt' => new PropertyBlueprint(
                    name: 'occurredAt',
                    sourceKey: 'occurredAt',
                    types: [
                        new TypeCandidate(DateTimeInterface::class, false),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    isPromoted: true,
                ),
                'scheduledOn' => new PropertyBlueprint(
                    name: 'scheduledOn',
                    sourceKey: 'scheduledOn',
                    types: [
                        new TypeCandidate(DateTimeInterface::class, false),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    isPromoted: true,
                    dateFormat: 'Y-m-d',
                ),
                'flexibleDate' => new PropertyBlueprint(
                    name: 'flexibleDate',
                    sourceKey: 'flexibleDate',
                    types: [
                        new TypeCandidate(DateTimeInterface::class, false),
                        new TypeCandidate('string', true),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    isPromoted: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString(
            "if (\$val instanceof \\DateTimeInterface) {\n                    \$v_occurredAt = \$val;\n                } elseif (\\is_string(\$val) && \$val !== '') {\n                    \$v_occurredAt = new \\DateTimeImmutable(\$val);",
            $code,
        );
        self::assertStringContainsString(
            "throw new \\TypeError('Expected date string, timestamp or \\DateTimeInterface, got ' . \\get_debug_type(\$val));",
            $code,
        );
        self::assertStringContainsString(
            "if (\$val instanceof \\DateTimeInterface) {\n                \$v_scheduledOn = \$val;\n            } elseif (\\is_string(\$val)) {\n                \$dt = \\DateTimeImmutable::createFromFormat('!Y-m-d', \$val);",
            $code,
        );
        self::assertStringContainsString(
            'if (!$matched_flexibleDate && $val instanceof \DateTimeInterface)',
            $code,
        );
        self::assertStringContainsString(
            '$v_flexibleDate = new \DateTimeImmutable($val);',
            $code,
        );
    }
}

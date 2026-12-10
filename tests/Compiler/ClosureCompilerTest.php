<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Compiler;

use Countable;
use DateTimeImmutable;
use DateTimeInterface;
use Jentry\Hydrator\Compiler\ClosureCompiler;
use Jentry\Hydrator\Metadata\ClassBlueprint;
use Jentry\Hydrator\Metadata\PropertyBlueprint;
use Jentry\Hydrator\Metadata\TypeCandidate;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\AddressType;
use Jentry\Hydrator\Tests\Fixture\CustomDateTimeInterface;
use Jentry\Hydrator\Tests\Fixture\DateTimeInterfaceDto;
use Jentry\Hydrator\Tests\Fixture\EnumUnionDto;
use Jentry\Hydrator\Tests\Fixture\Priority;
use Jentry\Hydrator\Tests\Fixture\UnionExtractDto;
use Jentry\Hydrator\Tests\Fixture\UnitStatus;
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
                    inConstructor: true,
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
                    inConstructor: true,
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
                    inConstructor: true,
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
                    inConstructor: true,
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
                    inConstructor: true,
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
                    inConstructor: true,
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
                    inConstructor: true,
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
                    inConstructor: true,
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
                    inConstructor: true,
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
                    inConstructor: true,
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
            "if (\$val instanceof \\DateTimeInterface) {\n                \$v_scheduledOn = \$val;\n            } elseif (\\is_string(\$val)) {\n                \$dt = \\DateTimeImmutable::createFromFormat('!Y-m-d', \$val);\n                \$dtErrors = \\DateTimeImmutable::getLastErrors();",
            $code,
        );
        self::assertStringContainsString(
            'if (!$matched_flexibleDate && $val instanceof \DateTimeInterface)',
            $code,
        );
        self::assertStringContainsString(
            '$dt = new \DateTimeImmutable($val);',
            $code,
        );
        self::assertStringContainsString(
            '$v_flexibleDate = $dt;',
            $code,
        );
        self::assertStringNotContainsString('strtotime', $code);
    }

    public function testCompileValidatesUnitEnumInterfacesObjectAndIterable(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'unitStatus' => new PropertyBlueprint(
                    name: 'unitStatus',
                    sourceKey: 'unitStatus',
                    types: [new TypeCandidate(UnitStatus::class, false)],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
                'countableOrString' => new PropertyBlueprint(
                    name: 'countableOrString',
                    sourceKey: 'countableOrString',
                    types: [
                        new TypeCandidate(Countable::class, false),
                        new TypeCandidate('string', true),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
                'payload' => new PropertyBlueprint(
                    name: 'payload',
                    sourceKey: 'payload',
                    types: [
                        new TypeCandidate('object', true),
                        new TypeCandidate('iterable', true),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString(
            'if (!($val instanceof \Jentry\Hydrator\Tests\Fixture\UnitStatus))',
            $code,
        );
        self::assertStringContainsString(
            'if (!$matched_countableOrString && $val instanceof \Countable)',
            $code,
        );
        self::assertStringContainsString(
            'if (!(\is_object($val) || \is_iterable($val)))',
            $code,
        );
    }

    public function testCompileUnionTypeHonorsDateFormatAndSortsCandidatesByPriority(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: UnionExtractDto::class,
            properties: [
                'formattedDate' => new PropertyBlueprint(
                    name: 'formattedDate',
                    sourceKey: 'formattedDate',
                    types: [
                        new TypeCandidate('string', true),
                        new TypeCandidate(DateTimeImmutable::class, false),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                    dateFormat: 'Y-m-d',
                ),
                'status' => new PropertyBlueprint(
                    name: 'status',
                    sourceKey: 'status',
                    types: [
                        new TypeCandidate('string', true),
                        new TypeCandidate(AddressType::class, false),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString(
            "elseif (!\$matched_formattedDate && \\is_string(\$val) && (false !== (\$dt = \\DateTimeImmutable::createFromFormat('!Y-m-d', \$val)))) {\n                \$dtErrors = \\DateTimeImmutable::getLastErrors();",
            $code,
        );
        self::assertStringNotContainsString('strtotime', $code);

        $enumPos = strpos($code, '\Jentry\Hydrator\Tests\Fixture\AddressType::tryFrom($val)');
        $stringPos = strpos($code, 'if (!$matched_status && \is_string($val))');
        self::assertIsInt($enumPos);
        self::assertIsInt($stringPos);
        self::assertLessThan($stringPos, $enumPos);
    }

    public function testCompileCollectionAcceptsPrebuiltDtosAndExtractsIterables(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'addresses' => new PropertyBlueprint(
                    name: 'addresses',
                    sourceKey: 'addresses',
                    types: [new TypeCandidate('iterable', true)],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                    collectionOf: Address::class,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString(
            'if ($itemData instanceof \Jentry\Hydrator\Tests\Fixture\Address)',
            $code,
        );
        self::assertStringContainsString(
            '(\is_array($dto->addresses) ? $dto->addresses : \iterator_to_array($dto->addresses))',
            $code,
        );
    }

    public function testCompileExportsUnitEnumDefaultAndSupportsObjectConstructorDefault(): void
    {
        $compiler = new ClosureCompiler();
        $unitEnumBlueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'status' => new PropertyBlueprint(
                    name: 'status',
                    sourceKey: 'status',
                    types: [new TypeCandidate(UnitStatus::class, false)],
                    allowsNull: false,
                    hasDefault: true,
                    defaultValue: UnitStatus::ACTIVE,
                    inConstructor: true,
                ),
                'nonConstructorDate' => new PropertyBlueprint(
                    name: 'nonConstructorDate',
                    sourceKey: 'nonConstructorDate',
                    types: [new TypeCandidate(DateTimeImmutable::class, false)],
                    allowsNull: false,
                    hasDefault: true,
                    defaultValue: new DateTimeImmutable('2025-01-01T00:00:00+00:00'),
                    inConstructor: false,
                ),
            ],
        );

        $code = $compiler->compile($unitEnumBlueprint);

        self::assertStringContainsString(
            '$v_status = \Jentry\Hydrator\Tests\Fixture\UnitStatus::ACTIVE;',
            $code,
        );

        $objectDefaultBlueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'createdAt' => new PropertyBlueprint(
                    name: 'createdAt',
                    sourceKey: 'createdAt',
                    types: [new TypeCandidate(DateTimeImmutable::class, false)],
                    allowsNull: false,
                    hasDefault: true,
                    defaultValue: new DateTimeImmutable('2025-01-01T00:00:00+00:00'),
                    inConstructor: true,
                ),
            ],
        );

        $objectDefaultCode = $compiler->compile($objectDefaultBlueprint);
        self::assertStringContainsString('$ctorArgs = [];', $objectDefaultCode);
        self::assertStringContainsString('new \Jentry\Hydrator\Tests\Fixture\Address(...$ctorArgs);', $objectDefaultCode);
    }

    public function testCompilePatchRunsPipelineOnNullForNonNullableProperty(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'street' => new PropertyBlueprint(
                    name: 'street',
                    sourceKey: 'street',
                    types: [new TypeCandidate('string', true)],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                    pipeline: static function (?string $value): string { return $value ?? ''; }, // @phpstan-ignore-line
                ),
                'plain' => new PropertyBlueprint(
                    name: 'plain',
                    sourceKey: 'plain',
                    types: [new TypeCandidate('string', true)],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringNotContainsString("Property street cannot be null", $code);
        self::assertStringContainsString("Property plain cannot be null", $code);
    }

    public function testCompileRethrowsCompilationExceptionAndDoesNotCatchGenericThrowable(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'street' => new PropertyBlueprint(
                    name: 'street',
                    sourceKey: 'street',
                    types: [new TypeCandidate('string', true)],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString('use Jentry\Hydrator\Exception\CompilationException;', $code);
        self::assertStringContainsString('catch (CompilationException $e) {', $code);
        self::assertStringContainsString('catch (\TypeError|\ValueError|\Exception $e) {', $code);
        self::assertStringNotContainsString('catch (\Throwable', $code);
    }

    public function testCompileAllowsPostPipelineNullForNullableProperty(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'street' => new PropertyBlueprint(
                    name: 'street',
                    sourceKey: 'street',
                    types: [new TypeCandidate('string', true)],
                    allowsNull: true,
                    hasDefault: true,
                    defaultValue: null,
                    inConstructor: true,
                    pipeline: static function (string $value): ?string { return trim($value) === '' ? null : trim($value); },
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString("if (\$val === null) {\n                    \$v_street = null;\n                } else {", $code);
    }

    public function testCompileSkipsNonHydratablePropertyInHydratorAndPatcherButIncludesInExtractor(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'id' => new PropertyBlueprint(
                    name: 'id',
                    sourceKey: 'id',
                    types: [new TypeCandidate('int', true)],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
                'computed' => new PropertyBlueprint(
                    name: 'computed',
                    sourceKey: 'computed_field',
                    types: [new TypeCandidate('string', true)],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: false,
                    hydratable: false,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringNotContainsString('// --- Property: computed', $code);
        self::assertStringNotContainsString('// --- Patch property: computed', $code);
        self::assertStringContainsString("'computed_field' => \$dto->computed,", $code);
    }

    public function testCompileEmitsScopedPatchClonerForUserDefinedClassAndSkipsForInternalClass(): void
    {
        $compiler = new ClosureCompiler();

        $userBlueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'street' => new PropertyBlueprint(
                    name: 'street',
                    sourceKey: 'street',
                    types: [new TypeCandidate('string', true)],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
            ],
        );

        $userCode = $compiler->compile($userBlueprint);
        self::assertStringContainsString('$__patchCloner = \Closure::bind(', $userCode);
        self::assertStringContainsString('use ($__patchCloner)', $userCode);
        self::assertStringContainsString('$__patchCloner($dto, $mutations)', $userCode);

        $internalBlueprint = new ClassBlueprint(
            className: \stdClass::class,
            properties: [],
        );

        $internalCode = $compiler->compile($internalBlueprint);
        self::assertStringNotContainsString('$__patchCloner', $internalCode);
    }

    public function testCompileNonInstantiableDateTimeSubInterfaceUsesInstanceofOnly(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'customDate' => new PropertyBlueprint(
                    name: 'customDate',
                    sourceKey: 'customDate',
                    types: [new TypeCandidate(CustomDateTimeInterface::class, false)],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString('if (!($val instanceof \Jentry\Hydrator\Tests\Fixture\CustomDateTimeInterface))', $code);
        self::assertStringNotContainsString('new \Jentry\Hydrator\Tests\Fixture\CustomDateTimeInterface', $code);
    }

    public function testCompileUnionDtoPreservesNestedHydrationErrors(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: UnionExtractDto::class,
            properties: [
                'location' => new PropertyBlueprint(
                    name: 'location',
                    sourceKey: 'location',
                    types: [
                        new TypeCandidate(Address::class, false),
                        new TypeCandidate('string', true),
                    ],
                    allowsNull: false,
                    hasDefault: false,
                    defaultValue: null,
                    inConstructor: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString('$unionErrors_location = [];', $code);
        self::assertStringContainsString('catch (HydrationException $unionNested)', $code);
        self::assertStringContainsString('$unionErrors_location[] = \'\\Jentry\\Hydrator\\Tests\\Fixture\\Address: \' . $unionNested->getMessage();', $code);
    }

    public function testCompileExtractHandlesMixedObjectAndUnitEnum(): void
    {
        $compiler = new ClosureCompiler();
        $blueprint = new ClassBlueprint(
            className: Address::class,
            properties: [
                'payload' => new PropertyBlueprint(
                    name: 'payload',
                    sourceKey: 'payload',
                    types: [],
                    allowsNull: true,
                    hasDefault: true,
                    defaultValue: null,
                    inConstructor: true,
                ),
                'extra' => new PropertyBlueprint(
                    name: 'extra',
                    sourceKey: 'extra',
                    types: [new TypeCandidate('object', true)],
                    allowsNull: true,
                    hasDefault: true,
                    defaultValue: null,
                    inConstructor: true,
                ),
                'status' => new PropertyBlueprint(
                    name: 'status',
                    sourceKey: 'status',
                    types: [new TypeCandidate(UnitStatus::class, false)],
                    allowsNull: false,
                    hasDefault: true,
                    defaultValue: UnitStatus::ACTIVE,
                    inConstructor: true,
                ),
            ],
        );

        $code = $compiler->compile($blueprint);

        self::assertStringContainsString("'payload' => \$hydrator->extractValue(\$dto->payload),", $code);
        self::assertStringContainsString("'extra' => \$hydrator->extractValue(\$dto->extra),", $code);
        self::assertStringContainsString("'status' => \$dto->status->name,", $code);
    }
}

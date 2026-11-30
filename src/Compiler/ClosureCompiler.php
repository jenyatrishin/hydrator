<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Compiler;

use Jentry\Hydrator\Metadata\ClassBlueprint;
use Jentry\Hydrator\Metadata\PropertyBlueprint;
use Jentry\Hydrator\Metadata\TypeCandidate;
use BackedEnum;
use ReflectionEnum;

final class ClosureCompiler
{
    public function __construct(
        private readonly ClosureCodeExtractor $closureExtractor = new ClosureCodeExtractor(),
    ) {}

    /**
     * @param ClassBlueprint<object> $blueprint
     */
    public function compile(ClassBlueprint $blueprint): string
    {
        $className = '\\' . ltrim($blueprint->className, '\\');
        $compiledAt = time();
        $sourcesExport = var_export($blueprint->sourceFiles, true);

        $hydrateBlocks = [];
        $patchBlocks = [];
        $constructorArgs = [];
        $hasPostInit = false;
        $extractEntries = [];

        foreach ($blueprint->properties as $prop) {
            $hydrateBlocks[] = $this->compileHydratePropertyBlock($prop);
            $patchBlocks[] = $this->compilePatchPropertyBlock($prop);

            if (!$prop->ignoreExtract) {
                $extractEntries[] = $this->compileExtractEntry($prop);
            }

            if ($prop->isPromoted) {
                $constructorArgs[] = "                {$prop->name}: \$v_{$prop->name},";
            } else {
                $hasPostInit = true;
            }
        }

        $hydrateCode = implode("\n\n", $hydrateBlocks);
        $patchCode = implode("\n\n", $patchBlocks);
        $constructorCode = implode("\n", $constructorArgs);
        $extractCode = implode("\n", $extractEntries);

        $postInitCode = $hasPostInit
            ? "\n            if (\$postInit !== []) {\n                \$instance = clone(\$instance, \$postInit);\n            }"
            : '';

        return <<<PHP
        <?php

        declare(strict_types=1);

        use Jentry\Hydrator\Exception\HydrationException;
        use Jentry\Hydrator\Hydrator;

        /**
         * Auto-generated Hydrator & Patcher cache for {$className}
         * Compiled at: {$compiledAt}
         */
        return [
            'compiled_at' => {$compiledAt},
            'sources' => {$sourcesExport},
            'hydrator' => static function (array \$data, Hydrator \$hydrator): {$className} {
                \$errors = [];
                \$postInit = [];

        {$hydrateCode}

                if (\$errors !== []) {
                    throw new HydrationException(\$errors);
                }

                \$instance = new {$className}(
        {$constructorCode}
                );{$postInitCode}

                return \$instance;
            },
            'patcher' => static function ({$className} \$dto, array \$changes, Hydrator \$hydrator): {$className} {
                if (\$changes === []) {
                    return clone \$dto;
                }

                \$errors = [];
                \$mutations = [];

        {$patchCode}

                if (\$errors !== []) {
                    throw new HydrationException(\$errors);
                }

                return \$mutations === [] ? clone \$dto : clone(\$dto, \$mutations);
            },
            'extractor' => static function ({$className} \$dto, Hydrator \$hydrator): array {
                return [{$extractCode}];
            },
        ];

        PHP;
    }

    private function compilePatchPropertyBlock(PropertyBlueprint $prop): string
    {
        $var = '$v_' . $prop->name;
        $keyExport = var_export($prop->sourceKey, true);
        $nameExport = var_export($prop->name, true);

        $pipelineExpr = '$raw';
        if ($prop->pipeline !== null) {
            $inlinedClosure = $this->closureExtractor->extract($prop->pipeline, 'pipeline');
            $pipelineExpr = "(\$raw |> {$inlinedClosure})";
        }

        $typeResolutionCode = $this->compileTypeResolution($prop, $var, $keyExport);

        $nullBranch = $prop->allowsNull
            ? "\$mutations[{$nameExport}] = null;"
            : "\$errors[{$keyExport}] = 'Property {$prop->name} cannot be null';";

        return <<<PHP
                // --- Patch property: {$prop->name} (from {$keyExport}) ---
                if (\array_key_exists({$keyExport}, \$changes)) {
                    \$raw = \$changes[{$keyExport}];
                    if (\$raw === null) {
                        {$nullBranch}
                    } else {
                        try {
                            \$val = {$pipelineExpr};
        {$typeResolutionCode}
                            \$mutations[{$nameExport}] = {$var};
                        } catch (HydrationException \$nested) {
                            foreach (\$nested->errors as \$nPath => \$nMsg) {
                                \$errors[{$keyExport} . '.' . \$nPath] = \$nMsg;
                            }
                        } catch (\Throwable \$e) {
                            \$errors[{$keyExport}] = \$e->getMessage();
                        }
                    }
                }
        PHP;
    }

    private function compileHydratePropertyBlock(PropertyBlueprint $prop): string
    {
        $var = '$v_' . $prop->name;
        $keyExport = var_export($prop->sourceKey, true);
        $nameExport = var_export($prop->name, true);

        // 1. Logic when key does not exist in the array
        if ($prop->hasDefault) {
            $defaultExport = $this->exportValue($prop->defaultValue);
            $missingBranch = $prop->isPromoted
                ? "{$var} = {$defaultExport};"
                : "// Default outside constructor remains untouched";
        } elseif ($prop->allowsNull) {
            $missingBranch = $prop->isPromoted
                ? "{$var} = null;"
                : "\$postInit[{$nameExport}] = null;";
        } else {
            $missingBranch = "\$errors[{$keyExport}] = 'Missing required field';";
        }

        $pipelineExpr = '$raw';
        if ($prop->pipeline !== null) {
            $inlinedClosure = $this->closureExtractor->extract($prop->pipeline, 'pipeline');
            $pipelineExpr = "(\$raw |> {$inlinedClosure})";
        }

        $typeResolutionCode = $this->compileTypeResolution($prop, $var, $keyExport);

        $postAssign = !$prop->isPromoted
            ? "\n                \$postInit[{$nameExport}] = {$var};"
            : '';

        $nullCheck = $prop->allowsNull
            ? "if (\$raw === null) {\n            {$var} = null;{$postAssign}\n        } else "
            : '';

        return <<<PHP
            // --- Property: {$prop->name} (from {$keyExport}) ---
            if (!\array_key_exists({$keyExport}, \$data)) {
                {$missingBranch}
            } else {
                \$raw = \$data[{$keyExport}];
                {$nullCheck}{
                    try {
                        \$val = {$pipelineExpr};
        {$typeResolutionCode}{$postAssign}
                    } catch (HydrationException \$nested) {
                        foreach (\$nested->errors as \$nPath => \$nMsg) {
                            \$errors[{$keyExport} . '.' . \$nPath] = \$nMsg;
                        }
                    } catch (\Throwable \$e) {
                        \$errors[{$keyExport}] = \$e->getMessage();
                    }
                }
            }
        PHP;
    }

    private function exportValue(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }
        return var_export($value, true);
    }

    private function compileExtractEntry(PropertyBlueprint $prop): string
    {
        $keyExport = var_export($prop->sourceKey, true);
        $propAccess = "\$dto->{$prop->name}";

        if ($prop->normalize !== null) {
            $inlinedClosure = $this->closureExtractor->extract($prop->normalize, 'normalize');
            $expr = $prop->allowsNull
                ? "({$propAccess} !== null ? ({$propAccess} |> {$inlinedClosure}) : null)"
                : "({$propAccess} |> {$inlinedClosure})";

            return "            {$keyExport} => {$expr},";
        }

        // 2. DTO collection (#[MapFrom(collectionOf: TagDto::class)])
        if ($prop->collectionOf !== null) {
            $mapExpr = "\\array_map(static fn(object \$item): array => \$hydrator->extract(\$item), {$propAccess})";
            $expr = $prop->allowsNull
                ? "({$propAccess} !== null ? {$mapExpr} : null)"
                : $mapExpr;

            return "            {$keyExport} => {$expr},";
        }

        $types = $prop->types;
        if ($types === []) {
            return "            {$keyExport} => {$propAccess},";
        }

        if (count($types) === 1) {
            return $this->compileSingleExtractEntry($types[0], $prop, $keyExport, $propAccess);
        }

        return $this->compileUnionExtractEntry($types, $prop, $keyExport, $propAccess);
    }

    private function compileSingleExtractEntry(
        TypeCandidate $type,
        PropertyBlueprint $prop,
        string $keyExport,
        string $propAccess,
    ): string {
        if ($type->isBuiltin || $type->name === '') {
            return "            {$keyExport} => {$propAccess},";
        } elseif ($type->isEnum()) {
            $op = $prop->allowsNull ? '?->' : '->';
            return "            {$keyExport} => {$propAccess}{$op}value,";
        } elseif ($type->isDateTime()) {
            $op = $prop->allowsNull ? '?->' : '->';
            $format = $prop->dateFormat ? var_export($prop->dateFormat, true) : "\\DateTimeInterface::ATOM";

            return "            {$keyExport} => {$propAccess}{$op}format({$format}),";
        } elseif ($type->isDto()) {
            $expr = $prop->allowsNull
                ? "({$propAccess} !== null ? \$hydrator->extract({$propAccess}) : null)"
                : "\$hydrator->extract({$propAccess})";
            return "            {$keyExport} => {$expr},";
        }
        return "            {$keyExport} => {$propAccess},";
    }

    /**
     * @param list<TypeCandidate> $types
     */
    private function compileUnionExtractEntry(
        array $types,
        PropertyBlueprint $prop,
        string $keyExport,
        string $propAccess,
    ): string {
        $sortedTypes = $types;
        usort($sortedTypes, static fn (TypeCandidate $a, TypeCandidate $b): int => $a->priority() <=> $b->priority());

        $arms = [];
        foreach ($sortedTypes as $type) {
            if ($type->isBuiltin || $type->name === '') {
                continue;
            }

            $fqcn = '\\' . ltrim($type->name, '\\');

            if ($type->isEnum()) {
                $arms[] = "                {$propAccess} instanceof {$fqcn} => {$propAccess}->value,";
            } elseif ($type->isDateTime()) {
                $format = $prop->dateFormat ? var_export($prop->dateFormat, true) : "\\DateTimeInterface::ATOM";
                $arms[] = "                {$propAccess} instanceof {$fqcn} => {$propAccess}->format({$format}),";
            } elseif ($type->isDto()) {
                $arms[] = "                {$propAccess} instanceof {$fqcn} => \$hydrator->extract({$propAccess}),";
            }
        }

        if ($arms === []) {
            return "            {$keyExport} => {$propAccess},";
        }

        $arms[] = "                default => {$propAccess},";
        $armsCode = implode("\n", $arms);

        return "            {$keyExport} => match (true) {\n{$armsCode}\n            },";
    }

    private function compileTypeResolution(PropertyBlueprint $prop, string $var, string $keyExport): string
    {
        if ($prop->collectionOf !== null) {
            return $this->compileCollectionResolution($prop, $var, $keyExport);
        }

        if ($prop->types === []) {
            return "                        {$var} = \$val;";
        }

        if (count($prop->types) === 1) {
            return $this->compileSingleType($prop->types[0], $prop, $var);
        }

        return $this->compileUnionType($prop->types, $prop, $var);
    }

    private function compileCollectionResolution(PropertyBlueprint $prop, string $var, string $keyExport): string
    {
        $itemClass = '\\' . ltrim((string)$prop->collectionOf, '\\') . '::class';
        return <<<PHP
                        if (!\is_iterable(\$val)) {
                            throw new \TypeError('Expected iterable, got ' . \get_debug_type(\$val));
                        }
                        {$var} = [];
                        foreach (\$val as \$idx => \$itemData) {
                            if (!\is_array(\$itemData)) {
                                throw new \TypeError("Element at index [{\$idx}] must be an array");
                            }
                            try {
                                {$var}[\$idx] = \$hydrator->hydrate(\$itemData, {$itemClass});
                            } catch (HydrationException \$nestedItem) {
                                foreach (\$nestedItem->errors as \$nPath => \$nMsg) {
                                    \$errors[{$keyExport} . '[' . \$idx . '].' . \$nPath] = \$nMsg;
                                }
                            }
                        }
            PHP;
    }

    private function compileSingleType(TypeCandidate $type, PropertyBlueprint $prop, string $var): string
    {
        // 1. DateTimeImmutable / DateTimeInterface
        if ($type->isDateTime()) {
            $declaredType = '\\' . ltrim($type->name, '\\');
            $dtClass = ($declaredType === '\\' . \DateTimeInterface::class)
                ? '\\DateTimeImmutable'
                : $declaredType;

            if ($prop->dateFormat !== null) {
                $fmt = var_export('!' . ltrim($prop->dateFormat, '!'), true);
                $rawFmt = var_export($prop->dateFormat, true);

                return <<<PHP
                        if (\$val instanceof {$declaredType}) {
                            {$var} = \$val;
                        } elseif (\is_string(\$val)) {
                            \$dt = {$dtClass}::createFromFormat({$fmt}, \$val);
                            if (\$dt === false) {
                                throw new \ValueError("Invalid date format, expected {$rawFmt}");
                            }
                            {$var} = \$dt;
                        } else {
                            throw new \TypeError('Expected date string or {$declaredType}, got ' . \get_debug_type(\$val));
                        }
            PHP;
            }

            return <<<PHP
                        if (\$val instanceof {$declaredType}) {
                            {$var} = \$val;
                        } elseif (\is_string(\$val) && \$val !== '') {
                            {$var} = new {$dtClass}(\$val);
                        } elseif (\is_int(\$val)) {
                            {$var} = (new {$dtClass}())->setTimestamp(\$val);
                        } else {
                            throw new \TypeError('Expected date string, timestamp or {$declaredType}, got ' . \get_debug_type(\$val));
                        }
        PHP;
        }

        // 2. BackedEnum
        if ($type->isEnum()) {
            $enumClass = '\\' . ltrim($type->name, '\\');
            $backingCheck = $this->getEnumBackingCheck($type);
            return <<<PHP
                        if (\$val instanceof {$enumClass}) {
                            {$var} = \$val;
                        } elseif ({$backingCheck['condition']}) {
                            {$var} = {$enumClass}::from(\$val);
                        } else {
                            throw new \TypeError('Enum {$enumClass} expects {$backingCheck['expected']}, got ' . \get_debug_type(\$val));
                        }
        PHP;
        }

        if ($type->isDto()) {
            $dtoClass = '\\' . ltrim($type->name, '\\');
            return <<<PHP
                        if (\$val instanceof {$dtoClass}) {
                            {$var} = \$val;
                        } elseif (\is_array(\$val)) {
                            {$var} = \$hydrator->hydrate(\$val, {$dtoClass}::class);
                        } else {
                            throw new \TypeError('Expected array or {$dtoClass}, got ' . \get_debug_type(\$val));
                        }
        PHP;
        }

        $check = $this->getScalarCondition($type->name);
        $cast = $type->name === 'float' ? '(float) $val' : '$val';

        return <<<PHP
                        if (!{$check}) {
                            throw new \TypeError('Expected {$type->name}, got ' . \get_debug_type(\$val));
                        }
                        {$var} = {$cast};
    PHP;
    }

    /**
     * @return array{condition: string, expected: string}
     */
    private function getEnumBackingCheck(TypeCandidate $type): array
    {
        $enumName = ltrim($type->name, '\\');
        if (enum_exists($enumName)) {
            $backingType = (new ReflectionEnum($enumName))->getBackingType()?->getName();

            if ($backingType === 'int') {
                return [
                    'condition' => '\is_int($val)',
                    'expected' => 'int',
                ];
            }

            if ($backingType === 'string') {
                return [
                    'condition' => '\is_string($val)',
                    'expected' => 'string',
                ];
            }
        }

        return [
            'condition' => '(\is_int($val) || \is_string($val))',
            'expected' => 'int|string',
        ];
    }

    /**
     * @param string $typeName
     * @return string
     */
    private function getScalarCondition(string $typeName): string
    {
        return match ($typeName) {
            'string' => '\is_string($val)',
            'int'    => '\is_int($val)',
            'float'  => '(\is_float($val) || \is_int($val))',
            'bool'   => '\is_bool($val)',
            'array'  => '\is_array($val)',
            'true'   => '($val === true)',
            'false'  => '($val === false)',
            default  => 'true',
        };
    }

    /**
     * @param list<TypeCandidate> $types
     */
    private function compileUnionType(array $types, PropertyBlueprint $prop, string $var): string
    {
        $branches = [];
        $expectedNames = array_map(static fn(TypeCandidate $t): string => $t->name, $types);
        $expectedUnionStr = implode('|', $expectedNames);

        $allScalars = array_reduce(
            $types,
            static fn(bool $carry, TypeCandidate $t): bool => $carry && $t->isBuiltin,
            true,
        );

        if ($allScalars && !in_array('float', $expectedNames, true)) {
            $conditions = array_map(fn(TypeCandidate $t): string => $this->getScalarCondition($t->name), $types);
            $joinedCond = implode(' || ', $conditions);

            return <<<PHP
                        if (!({$joinedCond})) {
                            throw new \TypeError('Expected {$expectedUnionStr}, got ' . \get_debug_type(\$val));
                        }
                        {$var} = \$val;
        PHP;
        }


        $AssignDone = '$matched_' . $prop->name;
    $lines = ["                        {$AssignDone} = false;"];

    foreach ($types as $type) {
        if ($type->isEnum()) {
            $enumClass = '\\' . ltrim($type->name, '\\');
            $backingCheck = $this->getEnumBackingCheck($type);
            $lines[] = <<<PHP
                        if (!{$AssignDone} && \$val instanceof {$enumClass}) {
                            {$var} = \$val;
                            {$AssignDone} = true;
                        } elseif (!{$AssignDone} && {$backingCheck['condition']} && (null !== (\$enumVal = {$enumClass}::tryFrom(\$val)))) {
                            {$var} = \$enumVal;
                            {$AssignDone} = true;
                        }
            PHP;
        } elseif ($type->isDateTime()) {
            $declaredType = '\\' . ltrim($type->name, '\\');
            $dtClass = ($declaredType === '\\' . \DateTimeInterface::class)
                ? '\\DateTimeImmutable'
                : $declaredType;
            $lines[] = <<<PHP
                        if (!{$AssignDone} && \$val instanceof {$declaredType}) {
                            {$var} = \$val;
                            {$AssignDone} = true;
                        } elseif (!{$AssignDone} && \is_string(\$val) && (\$ts = \strtotime(\$val)) !== false) {
                            {$var} = new {$dtClass}(\$val);
                            {$AssignDone} = true;
                        }
            PHP;
        } elseif ($type->isDto()) {
            $dtoClass = '\\' . ltrim($type->name, '\\');
            $lines[] = <<<PHP
                        if (!{$AssignDone} && \$val instanceof {$dtoClass}) {
                            {$var} = \$val;
                            {$AssignDone} = true;
                        } elseif (!{$AssignDone} && \is_array(\$val)) {
                            try {
                                {$var} = \$hydrator->hydrate(\$val, {$dtoClass}::class);
                                {$AssignDone} = true;
                            } catch (HydrationException) {
                                // Пробуем следующий тип в Union
                            }
                        }
            PHP;
        } else {
            $cond = $this->getScalarCondition($type->name);
            $cast = $type->name === 'float' ? '(float) $val' : '$val';
            $lines[] = <<<PHP
                        if (!{$AssignDone} && {$cond}) {
                            {$var} = {$cast};
                            {$AssignDone} = true;
                        }
            PHP;
        }
    }

    $lines[] = <<<PHP
                        if (!{$AssignDone}) {
                            throw new \TypeError('Expected {$expectedUnionStr}, got ' . \get_debug_type(\$val));
                        }
    PHP;

        return implode("\n", $lines);
    }
}

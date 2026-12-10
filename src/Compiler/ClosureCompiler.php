<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Compiler;

use InvalidArgumentException;
use Jentry\Hydrator\Metadata\ClassBlueprint;
use Jentry\Hydrator\Metadata\PropertyBlueprint;
use Jentry\Hydrator\Metadata\TypeCandidate;
use ReflectionClass;
use ReflectionEnum;
use UnitEnum;

final class ClosureCompiler
{
    private const string ISO_DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i';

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

        $sourceFingerprints = [];
        foreach ($blueprint->sourceFiles as $sourceFile) {
            $fileHash = is_file($sourceFile) ? @hash_file('xxh3', $sourceFile) : false;
            if ($fileHash !== false) {
                $sourceFingerprints[$sourceFile] = $fileHash;
            }
        }
        $sourceFingerprintsExport = var_export($sourceFingerprints, true);

        $hydrateBlocks = [];
        $patchBlocks = [];
        $constructorArgs = [];
        $hasPostInit = false;
        $extractEntries = [];

        $useDynamicCtorArgs = false;
        foreach ($blueprint->properties as $prop) {
            if ($prop->hydratable && $prop->inConstructor && $prop->hasDefault && !$this->isExportableValue($prop->defaultValue)) {
                $useDynamicCtorArgs = true;
                break;
            }
        }

        foreach ($blueprint->properties as $prop) {
            if ($prop->hydratable) {
                $hydrateBlocks[] = $this->compileHydratePropertyBlock($prop, $useDynamicCtorArgs);
                $patchBlocks[] = $this->compilePatchPropertyBlock($prop);

                if ($prop->inConstructor && !$useDynamicCtorArgs) {
                    $constructorArgs[] = "                {$prop->name}: \$v_{$prop->name},";
                } elseif (!$prop->inConstructor) {
                    $hasPostInit = true;
                }
            }

            if (!$prop->ignoreExtract) {
                $extractEntries[] = $this->compileExtractEntry($prop);
            }
        }

        $hydrateCode = implode("\n\n", $hydrateBlocks);
        $patchCode = implode("\n\n", $patchBlocks);
        $constructorCode = implode("\n", $constructorArgs);
        $extractCode = implode("\n", $extractEntries);

        $ctorArgsInit = $useDynamicCtorArgs ? "\n        \$ctorArgs = [];" : '';
        $instantiateCode = $useDynamicCtorArgs
            ? "\$instance = new {$className}(...\$ctorArgs);"
            : "\$instance = new {$className}(\n{$constructorCode}\n        );";

        $postInitCode = $hasPostInit
            ? "\n            if (\$postInit !== []) {\n                \$instance = clone(\$instance, \$postInit);\n            }"
            : '';

        $useScopedCloner = $patchBlocks !== [] && !(new ReflectionClass($blueprint->className))->isInternal();
        $scopedClonerSetup = $useScopedCloner
            ? <<<PHP
            \$__patchCloner = \Closure::bind(
                static function ({$className} \$dto, array \$mutations): {$className} {
                    return clone(\$dto, \$mutations);
                },
                null,
                {$className}::class,
            );


            PHP
            : '';
        $patcherUseClause = $useScopedCloner ? ' use ($__patchCloner)' : '';
        $patchCloneExpr = $useScopedCloner
            ? '$__patchCloner($dto, $mutations)'
            : 'clone($dto, $mutations)';

        return <<<PHP
        <?php

        declare(strict_types=1);

        use Jentry\Hydrator\Exception\CompilationException;
        use Jentry\Hydrator\Exception\HydrationException;
        use Jentry\Hydrator\Hydrator;

        /**
         * Auto-generated Hydrator & Patcher cache for {$className}
         * Compiled at: {$compiledAt}
         */
        {$scopedClonerSetup}return [
            'compiled_at' => {$compiledAt},
            'sources' => {$sourcesExport},
            'source_fingerprints' => {$sourceFingerprintsExport},
            'hydrator' => static function (array \$data, Hydrator \$hydrator): {$className} {
                \$errors = [];
                \$postInit = [];{$ctorArgsInit}

        {$hydrateCode}

                if (\$errors !== []) {
                    throw new HydrationException(\$errors);
                }

                {$instantiateCode}{$postInitCode}

                return \$instance;
            },
            'patcher' => static function ({$className} \$dto, array \$changes, Hydrator \$hydrator){$patcherUseClause}: {$className} {
                if (\$changes === []) {
                    return clone \$dto;
                }

                \$errors = [];
                \$mutations = [];

        {$patchCode}

                if (\$errors !== []) {
                    throw new HydrationException(\$errors);
                }

                return \$mutations === [] ? clone \$dto : {$patchCloneExpr};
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
        $resolutionBlock = $this->wrapNullablePipelineResolution($prop, $var, $typeResolutionCode);

        if ($prop->allowsNull || $prop->pipeline === null) {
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
            {$resolutionBlock}
                                \$mutations[{$nameExport}] = {$var};
                            } catch (CompilationException \$e) {
                                throw \$e;
                            } catch (HydrationException \$nested) {
                                foreach (\$nested->errors as \$nPath => \$nMsg) {
                                    \$errors[{$keyExport} . '.' . \$nPath] = \$nMsg;
                                }
                            } catch (\TypeError|\ValueError|\Exception \$e) {
                                \$errors[{$keyExport}] = \$e->getMessage();
                            }
                        }
                    }
            PHP;
        }

        return <<<PHP
                // --- Patch property: {$prop->name} (from {$keyExport}) ---
                if (\array_key_exists({$keyExport}, \$changes)) {
                    \$raw = \$changes[{$keyExport}];
                    try {
                        \$val = {$pipelineExpr};
        {$typeResolutionCode}
                        \$mutations[{$nameExport}] = {$var};
                    } catch (CompilationException \$e) {
                        throw \$e;
                    } catch (HydrationException \$nested) {
                        foreach (\$nested->errors as \$nPath => \$nMsg) {
                            \$errors[{$keyExport} . '.' . \$nPath] = \$nMsg;
                        }
                    } catch (\TypeError|\ValueError|\Exception \$e) {
                        \$errors[{$keyExport}] = \$e->getMessage();
                    }
                }
        PHP;
    }

    private function compileHydratePropertyBlock(PropertyBlueprint $prop, bool $useDynamicCtorArgs = false): string
    {
        $var = '$v_' . $prop->name;
        $keyExport = var_export($prop->sourceKey, true);
        $nameExport = var_export($prop->name, true);

        // 1. Logic when key does not exist in the array
        if ($prop->hasDefault) {
            if ($prop->inConstructor) {
                if ($useDynamicCtorArgs && !$this->isExportableValue($prop->defaultValue)) {
                    $missingBranch = '// Object default handled natively by constructor';
                } elseif ($useDynamicCtorArgs) {
                    $missingBranch = "\$ctorArgs[{$nameExport}] = {$this->exportValue($prop->defaultValue)};";
                } else {
                    $missingBranch = "{$var} = {$this->exportValue($prop->defaultValue)};";
                }
            } else {
                $missingBranch = '// Default outside constructor remains untouched';
            }
        } elseif ($prop->allowsNull) {
            if ($prop->inConstructor) {
                $missingBranch = $useDynamicCtorArgs
                    ? "\$ctorArgs[{$nameExport}] = null;"
                    : "{$var} = null;";
            } else {
                $missingBranch = "\$postInit[{$nameExport}] = null;";
            }
        } else {
            $missingBranch = "\$errors[{$keyExport}] = 'Missing required field';";
        }

        $pipelineExpr = '$raw';
        if ($prop->pipeline !== null) {
            $inlinedClosure = $this->closureExtractor->extract($prop->pipeline, 'pipeline');
            $pipelineExpr = "(\$raw |> {$inlinedClosure})";
        }

        $typeResolutionCode = $this->compileTypeResolution($prop, $var, $keyExport);
        $resolutionBlock = $this->wrapNullablePipelineResolution($prop, $var, $typeResolutionCode);

        if (!$prop->inConstructor) {
            $postAssign = "\n                \$postInit[{$nameExport}] = {$var};";
        } elseif ($useDynamicCtorArgs) {
            $postAssign = "\n                \$ctorArgs[{$nameExport}] = {$var};";
        } else {
            $postAssign = '';
        }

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
        {$resolutionBlock}{$postAssign}
                    } catch (CompilationException \$e) {
                        throw \$e;
                    } catch (HydrationException \$nested) {
                        foreach (\$nested->errors as \$nPath => \$nMsg) {
                            \$errors[{$keyExport} . '.' . \$nPath] = \$nMsg;
                        }
                    } catch (\TypeError|\ValueError|\Exception \$e) {
                        \$errors[{$keyExport}] = \$e->getMessage();
                    }
                }
            }
        PHP;
    }

    private function isExportableValue(mixed $value): bool
    {
        if ($value instanceof UnitEnum) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (!$this->isExportableValue($item)) {
                    return false;
                }
            }

            return true;
        }

        return !is_object($value);
    }

    private function exportValue(mixed $value): string
    {
        if ($value instanceof UnitEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }

        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }

            $isList = array_is_list($value);
            $items = [];
            foreach ($value as $k => $v) {
                $exportedVal = $this->exportValue($v);
                $items[] = $isList
                    ? $exportedVal
                    : var_export($k, true) . ' => ' . $exportedVal;
            }

            return '[' . implode(', ', $items) . ']';
        }

        if (is_object($value)) {
            throw new InvalidArgumentException(
                sprintf('Default value of object type "%s" cannot be exported for AOT compilation.', $value::class),
            );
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
            $iterableExpr = "(\\is_array({$propAccess}) ? {$propAccess} : \\iterator_to_array({$propAccess}))";
            $mapExpr = "\\array_map(static fn(object \$item): array => \$hydrator->extract(\$item), {$iterableExpr})";
            $expr = $prop->allowsNull
                ? "({$propAccess} !== null ? {$mapExpr} : null)"
                : $mapExpr;

            return "            {$keyExport} => {$expr},";
        }

        $types = $prop->types;
        if ($types === []) {
            $dateFmtArg = $prop->dateFormat !== null ? ', ' . var_export($prop->dateFormat, true) : '';
            return "            {$keyExport} => \$hydrator->extractValue({$propAccess}{$dateFmtArg}),";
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
        if ($type->isBuiltin) {
            if ($type->name === 'object') {
                $dateFmtArg = $prop->dateFormat !== null ? ', ' . var_export($prop->dateFormat, true) : '';
                return "            {$keyExport} => \$hydrator->extractValue({$propAccess}{$dateFmtArg}),";
            }

            return "            {$keyExport} => {$propAccess},";
        } elseif ($type->isEnum()) {
            $op = $prop->allowsNull ? '?->' : '->';
            return "            {$keyExport} => {$propAccess}{$op}value,";
        } elseif ($type->isUnitEnum()) {
            $op = $prop->allowsNull ? '?->' : '->';
            return "            {$keyExport} => {$propAccess}{$op}name,";
        } elseif ($type->isDateTime()) {
            $op = $prop->allowsNull ? '?->' : '->';
            $format = $prop->dateFormat !== null ? var_export($prop->dateFormat, true) : "\\DateTimeInterface::ATOM";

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

        $hasObjectBuiltin = false;
        $arms = [];
        foreach ($sortedTypes as $type) {
            if ($type->isBuiltin) {
                if ($type->name === 'object') {
                    $hasObjectBuiltin = true;
                }
                continue;
            }

            $fqcn = '\\' . ltrim($type->name, '\\');

            if ($type->isEnum()) {
                $arms[] = "                {$propAccess} instanceof {$fqcn} => {$propAccess}->value,";
            } elseif ($type->isUnitEnum()) {
                $arms[] = "                {$propAccess} instanceof {$fqcn} => {$propAccess}->name,";
            } elseif ($type->isDateTime()) {
                $format = $prop->dateFormat !== null ? var_export($prop->dateFormat, true) : "\\DateTimeInterface::ATOM";
                $arms[] = "                {$propAccess} instanceof {$fqcn} => {$propAccess}->format({$format}),";
            } elseif ($type->isDto()) {
                $arms[] = "                {$propAccess} instanceof {$fqcn} => \$hydrator->extract({$propAccess}),";
            }
        }

        if ($arms === []) {
            if ($hasObjectBuiltin) {
                $dateFmtArg = $prop->dateFormat !== null ? ', ' . var_export($prop->dateFormat, true) : '';
                return "            {$keyExport} => \$hydrator->extractValue({$propAccess}{$dateFmtArg}),";
            }

            return "            {$keyExport} => {$propAccess},";
        }

        $defaultExpr = $hasObjectBuiltin
            ? "\$hydrator->extractValue({$propAccess}" . ($prop->dateFormat !== null ? ', ' . var_export($prop->dateFormat, true) : '') . ')'
            : $propAccess;
        $arms[] = "                default => {$defaultExpr},";
        $armsCode = implode("\n", $arms);

        return "            {$keyExport} => match (true) {\n{$armsCode}\n            },";
    }

    private function wrapNullablePipelineResolution(PropertyBlueprint $prop, string $var, string $typeResolutionCode): string
    {
        if (!$prop->allowsNull || $prop->pipeline === null) {
            return $typeResolutionCode;
        }

        return <<<PHP
                        if (\$val === null) {
                            {$var} = null;
                        } else {
        {$typeResolutionCode}
                        }
        PHP;
    }

    private function compileTypeResolution(PropertyBlueprint $prop, string $var, string $keyExport): string
    {
        if ($prop->collectionOf !== null) {
            return $this->compileCollectionResolution($prop->collectionOf, $var, $keyExport);
        }

        if ($prop->types === []) {
            return "                        {$var} = \$val;";
        }

        if (count($prop->types) === 1) {
            return $this->compileSingleType($prop->types[0], $prop, $var);
        }

        return $this->compileUnionType($prop->types, $prop, $var);
    }

    /**
     * @param class-string $collectionOf
     */
    private function compileCollectionResolution(string $collectionOf, string $var, string $keyExport): string
    {
        $itemFqcn = '\\' . ltrim($collectionOf, '\\');
        return <<<PHP
                        if (!\is_iterable(\$val)) {
                            throw new \TypeError('Expected iterable, got ' . \get_debug_type(\$val));
                        }
                        {$var} = [];
                        foreach (\$val as \$idx => \$itemData) {
                            if (\$itemData instanceof {$itemFqcn}) {
                                {$var}[\$idx] = \$itemData;
                                continue;
                            }
                            if (!\is_array(\$itemData)) {
                                throw new \TypeError('Element at index [' . \$idx . '] must be an array or {$itemFqcn}');
                            }
                            try {
                                {$var}[\$idx] = \$hydrator->hydrate(\$itemData, {$itemFqcn}::class);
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
            $dtClass = $this->resolveDateTimeClass($type);

            if ($dtClass === null) {
                return <<<PHP
                        if (!(\$val instanceof {$declaredType})) {
                            throw new \TypeError('Expected {$declaredType}, got ' . \get_debug_type(\$val));
                        }
                        {$var} = \$val;
            PHP;
            }

            if ($prop->dateFormat !== null) {
                $fmt = var_export('!' . ltrim($prop->dateFormat, '!'), true);
                $rawFmt = var_export($prop->dateFormat, true);

                return <<<PHP
                        if (\$val instanceof {$declaredType}) {
                            {$var} = \$val;
                        } elseif (\is_string(\$val)) {
                            \$dt = {$dtClass}::createFromFormat({$fmt}, \$val);
                            \$dtErrors = {$dtClass}::getLastErrors();
                            if (\$dt === false || (\$dtErrors !== false && (\$dtErrors['warning_count'] > 0 || \$dtErrors['error_count'] > 0))) {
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
                            \$dtErrors = {$dtClass}::getLastErrors();
                            if (\$dtErrors !== false && (\$dtErrors['warning_count'] > 0 || \$dtErrors['error_count'] > 0)) {
                                throw new \ValueError('Invalid date value');
                            }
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

        if (!$type->isBuiltin) {
            $fqcn = '\\' . ltrim($type->name, '\\');
            return <<<PHP
                        if (!(\$val instanceof {$fqcn})) {
                            throw new \TypeError('Expected {$fqcn}, got ' . \get_debug_type(\$val));
                        }
                        {$var} = \$val;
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
            'string'   => '\is_string($val)',
            'int'      => '\is_int($val)',
            'float'    => '(\is_float($val) || \is_int($val))',
            'bool'     => '\is_bool($val)',
            'array'    => '\is_array($val)',
            'object'   => '\is_object($val)',
            'iterable' => '\is_iterable($val)',
            'callable' => '\is_callable($val)',
            'true'     => '($val === true)',
            'false'    => '($val === false)',
            default    => 'true',
        };
    }

    /**
     * @param list<TypeCandidate> $types
     */
    private function compileUnionType(array $types, PropertyBlueprint $prop, string $var): string
    {
        $sortedTypes = $types;
        usort($sortedTypes, static fn(TypeCandidate $a, TypeCandidate $b): int => $a->priority() <=> $b->priority());

        $expectedNames = array_map(static fn(TypeCandidate $t): string => $t->name, $sortedTypes);
        $expectedUnionStr = implode('|', $expectedNames);

        $allScalars = array_reduce(
            $sortedTypes,
            static fn(bool $carry, TypeCandidate $t): bool => $carry && $t->isBuiltin,
            true,
        );

        if ($allScalars && !in_array('float', $expectedNames, true)) {
            $conditions = array_map(fn(TypeCandidate $t): string => $this->getScalarCondition($t->name), $sortedTypes);
            $joinedCond = implode(' || ', $conditions);

            return <<<PHP
                        if (!({$joinedCond})) {
                            throw new \TypeError('Expected {$expectedUnionStr}, got ' . \get_debug_type(\$val));
                        }
                        {$var} = \$val;
        PHP;
        }

        $assignDone = '$matched_' . $prop->name;
        $hasDtoCandidate = false;
        foreach ($sortedTypes as $type) {
            if ($type->isDto()) {
                $hasDtoCandidate = true;
                break;
            }
        }

        $unionErrorsVar = '$unionErrors_' . $prop->name;
        $lines = ["                        {$assignDone} = false;"];
        if ($hasDtoCandidate) {
            $lines[] = "                        {$unionErrorsVar} = [];";
        }

        foreach ($sortedTypes as $type) {
            if ($type->isEnum()) {
                $enumClass = '\\' . ltrim($type->name, '\\');
                $backingCheck = $this->getEnumBackingCheck($type);
                $lines[] = <<<PHP
                            if (!{$assignDone} && \$val instanceof {$enumClass}) {
                                {$var} = \$val;
                                {$assignDone} = true;
                            } elseif (!{$assignDone} && {$backingCheck['condition']} && (null !== (\$enumVal = {$enumClass}::tryFrom(\$val)))) {
                                {$var} = \$enumVal;
                                {$assignDone} = true;
                            }
                PHP;
            } elseif ($type->isDateTime()) {
                $declaredType = '\\' . ltrim($type->name, '\\');
                $dtClass = $this->resolveDateTimeClass($type);
                if ($dtClass === null) {
                    $lines[] = <<<PHP
                            if (!{$assignDone} && \$val instanceof {$declaredType}) {
                                {$var} = \$val;
                                {$assignDone} = true;
                            }
                PHP;
                } elseif ($prop->dateFormat !== null) {
                    $fmt = var_export('!' . ltrim($prop->dateFormat, '!'), true);
                    $lines[] = <<<PHP
                            if (!{$assignDone} && \$val instanceof {$declaredType}) {
                                {$var} = \$val;
                                {$assignDone} = true;
                            } elseif (!{$assignDone} && \is_string(\$val) && (false !== (\$dt = {$dtClass}::createFromFormat({$fmt}, \$val)))) {
                                \$dtErrors = {$dtClass}::getLastErrors();
                                if (\$dtErrors === false || (\$dtErrors['warning_count'] === 0 && \$dtErrors['error_count'] === 0)) {
                                    {$var} = \$dt;
                                    {$assignDone} = true;
                                }
                            }
                PHP;
                } else {
                    $isoPattern = var_export(self::ISO_DATE_PATTERN, true);
                    $lines[] = <<<PHP
                            if (!{$assignDone} && \$val instanceof {$declaredType}) {
                                {$var} = \$val;
                                {$assignDone} = true;
                            } elseif (!{$assignDone} && \is_string(\$val) && \preg_match({$isoPattern}, \$val) === 1) {
                                try {
                                    \$dt = new {$dtClass}(\$val);
                                    \$dtErrors = {$dtClass}::getLastErrors();
                                    if (\$dtErrors === false || (\$dtErrors['warning_count'] === 0 && \$dtErrors['error_count'] === 0)) {
                                        {$var} = \$dt;
                                        {$assignDone} = true;
                                    }
                                } catch (\Exception) {
                                    // Try next type in union
                                }
                            }
                PHP;
                }
            } elseif ($type->isDto()) {
                $dtoClass = '\\' . ltrim($type->name, '\\');
                $lines[] = <<<PHP
                            if (!{$assignDone} && \$val instanceof {$dtoClass}) {
                                {$var} = \$val;
                                {$assignDone} = true;
                            } elseif (!{$assignDone} && \is_array(\$val)) {
                                try {
                                    {$var} = \$hydrator->hydrate(\$val, {$dtoClass}::class);
                                    {$assignDone} = true;
                                } catch (HydrationException \$unionNested) {
                                    {$unionErrorsVar}[] = '{$dtoClass}: ' . \$unionNested->getMessage();
                                }
                            }
                PHP;
            } elseif (!$type->isBuiltin) {
                $fqcn = '\\' . ltrim($type->name, '\\');
                $lines[] = <<<PHP
                            if (!{$assignDone} && \$val instanceof {$fqcn}) {
                                {$var} = \$val;
                                {$assignDone} = true;
                            }
                PHP;
            } else {
                $cond = $this->getScalarCondition($type->name);
                $cast = $type->name === 'float' ? '(float) $val' : '$val';
                $lines[] = <<<PHP
                            if (!{$assignDone} && {$cond}) {
                                {$var} = {$cast};
                                {$assignDone} = true;
                            }
                PHP;
            }
        }

        if ($hasDtoCandidate) {
            $lines[] = <<<PHP
                        if (!{$assignDone}) {
                            \$unionDetail = {$unionErrorsVar} !== [] ? ' (' . \implode('; ', {$unionErrorsVar}) . ')' : '';
                            throw new \TypeError('Expected {$expectedUnionStr}, got ' . \get_debug_type(\$val) . \$unionDetail);
                        }
        PHP;
        } else {
            $lines[] = <<<PHP
                        if (!{$assignDone}) {
                            throw new \TypeError('Expected {$expectedUnionStr}, got ' . \get_debug_type(\$val));
                        }
        PHP;
        }

        return implode("\n", $lines);
    }

    private function resolveDateTimeClass(TypeCandidate $type): ?string
    {
        $normalized = ltrim($type->name, '\\');
        if ($normalized === \DateTimeInterface::class) {
            return '\\DateTimeImmutable';
        }

        if (!class_exists($normalized)) {
            return null;
        }

        return (new ReflectionClass($normalized))->isInstantiable()
            ? '\\' . $normalized
            : null;
    }
}

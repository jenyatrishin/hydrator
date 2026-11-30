<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Metadata;

use Jentry\Hydrator\Attribute\MapFrom;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;

final class ReflectionExtractor
{
    /** @var array<class-string, ClassBlueprint<object>> */
    private array $memoryCache = [];

    /**
     * @template T of object
     * @param class-string<T> $className
     * @return ClassBlueprint<T>
     * @throws \ReflectionException
     */
    public function extract(string $className): ClassBlueprint
    {
        if (isset($this->memoryCache[$className])) {
            /** @var ClassBlueprint<T> $cached */
            $cached = $this->memoryCache[$className];
            return $cached;
        }

        $blueprint = $this->doExtract($className);
        $this->memoryCache[$className] = $blueprint;

        return $blueprint;
    }

    /**
     * @template T of object
     * @param class-string<T> $className
     * @return ClassBlueprint<T>
     * @throws \ReflectionException
     */
    private function doExtract(string $className): ClassBlueprint
    {
        $refClass = new ReflectionClass($className);
        $constructorParams = [];

        foreach ($refClass->getConstructor()?->getParameters() ?? [] as $param) {
            $constructorParams[$param->getName()] = $param;
        }

        $properties = [];
        foreach ($refClass->getProperties(ReflectionProperty::IS_PUBLIC) as $prop) {
            if ($prop->isStatic()) {
                continue;
            }

            $name = $prop->getName();
            $param = $constructorParams[$name] ?? null;

            $attr = ($prop->getAttributes(MapFrom::class)[0] ?? $param?->getAttributes(MapFrom::class)[0] ?? null)
                ?->newInstance();

            $type = $prop->getType();

            $hasDefault = $param instanceof ReflectionParameter
                ? $param->isDefaultValueAvailable()
                : $prop->hasDefaultValue();

            $defaultValue = match (true) {
                $param instanceof ReflectionParameter && $param->isDefaultValueAvailable() => $param->getDefaultValue(),
                $prop->hasDefaultValue() => $prop->getDefaultValue(),
                default => null,
            };

            $properties[$name] = new PropertyBlueprint(
                name: $name,
                sourceKey: $attr->source ?? $name,
                types: $this->extractTypes($type),
                allowsNull: $type?->allowsNull() ?? true,
                hasDefault: $hasDefault,
                defaultValue: $defaultValue,
                isPromoted: $param !== null,
                pipeline: $attr?->pipeline,
                normalize: $attr?->normalize,
                collectionOf: $attr?->collectionOf,
                dateFormat: $attr?->dateFormat,
                ignoreExtract: $attr->ignoreExtract ?? false
            );
        }
        $sourceFiles = $this->collectSourceFiles($refClass);

        return new ClassBlueprint($className, $properties, $sourceFiles);
    }

    /**
     * Collect paths for related files (traits, parent class)
     *
     * @param ReflectionClass<object> $refClass
     *
     * @return list<non-empty-string>
     */
    private function collectSourceFiles(ReflectionClass $refClass): array
    {
        $files = [];

        $current = $refClass;
        while ($current !== false) {
            if ($file = $current->getFileName()) {
                $files[$file] = true;
            }
            foreach ($current->getTraits() as $trait) {
                if ($traitFile = $trait->getFileName()) {
                    $files[$traitFile] = true;
                }
            }
            $current = $current->getParentClass();
        }

        return array_keys($files);
    }

    /**
     * @param \ReflectionType|null $type
     * @return list<TypeCandidate>
     */
    private function extractTypes(?\ReflectionType $type): array
    {
        if ($type instanceof \ReflectionNamedType) {
            if ($type->getName() === 'null' || $type->getName() === 'mixed') {
                return [];
            }
            return [new TypeCandidate($type->getName(), $type->isBuiltin())];
        }

        if ($type instanceof \ReflectionUnionType) {
            $candidates = [];
            foreach ($type->getTypes() as $subType) {
                if ($subType instanceof \ReflectionNamedType && $subType->getName() !== 'null') {
                    $candidates[] = new TypeCandidate($subType->getName(), $subType->isBuiltin());
                }
            }

            usort(
                $candidates,
                static fn(TypeCandidate $a, TypeCandidate $b): int => $a->priority() <=> $b->priority(),
            );

            return $candidates;
        }

        return [];
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Metadata;

use InvalidArgumentException;
use Jentry\Hydrator\Attribute\MapFrom;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

final class ReflectionExtractor
{
    /** @var array<class-string, ClassBlueprint<object>> */
    private array $memoryCache = [];

    /**
     * @template T of object
     * @param class-string<T> $className
     * @return ClassBlueprint<T>
     * @throws \ReflectionException
     * @throws InvalidArgumentException
     */
    public function extract(string $className): ClassBlueprint
    {
        /** @var class-string<T> $normalizedClassName */
        $normalizedClassName = ltrim($className, '\\');

        if (isset($this->memoryCache[$normalizedClassName])) {
            /** @var ClassBlueprint<T> $cached */
            $cached = $this->memoryCache[$normalizedClassName];
            return $cached;
        }

        $blueprint = $this->doExtract($normalizedClassName);
        $this->memoryCache[$normalizedClassName] = $blueprint;

        return $blueprint;
    }

    /**
     * Evict a class blueprint from the in-memory reflection cache.
     *
     * @param class-string $className
     */
    public function invalidate(string $className): void
    {
        $normalizedClassName = ltrim($className, '\\');
        unset($this->memoryCache[$normalizedClassName]);
    }

    /**
     * Clear all cached blueprints from memory.
     */
    public function clearCache(): void
    {
        $this->memoryCache = [];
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
        $constructor = $refClass->getConstructor();
        if ($constructor !== null && !$constructor->isPublic()) {
            throw new InvalidArgumentException(
                sprintf('Class "%s" must have a public constructor.', $className),
            );
        }

        $constructorParams = [];

        foreach ($constructor?->getParameters() ?? [] as $param) {
            $constructorParams[$param->getName()] = $param;
        }

        $properties = [];
        foreach ($refClass->getProperties(ReflectionProperty::IS_PUBLIC) as $prop) {
            if ($prop->isStatic() || $prop->isVirtual()) {
                continue;
            }

            $name = $prop->getName();
            $param = $constructorParams[$name] ?? null;
            $hydratable = $param !== null || (!$prop->isPrivateSet() && !$prop->isProtectedSet());

            $attr = ($prop->getAttributes(MapFrom::class)[0] ?? $param?->getAttributes(MapFrom::class)[0] ?? null)
                ?->newInstance();

            $propType = $prop->getType();

            if ($param instanceof ReflectionParameter) {
                $hasDefault = $param->isDefaultValueAvailable();
                $defaultValue = $hasDefault ? $param->getDefaultValue() : null;
            } else {
                $hasDefault = $prop->hasDefaultValue();
                $defaultValue = $hasDefault ? $prop->getDefaultValue() : null;
            }

            [$types, $allowsNull] = $this->resolvePropertyTypes($propType, $param, $prop, $refClass);

            $properties[$name] = new PropertyBlueprint(
                name: $name,
                sourceKey: $attr->source ?? $name,
                types: $types,
                allowsNull: $allowsNull,
                hasDefault: $hasDefault,
                defaultValue: $defaultValue,
                inConstructor: $param !== null,
                pipeline: $attr?->pipeline,
                normalize: $attr?->normalize,
                collectionOf: $attr?->collectionOf,
                dateFormat: $attr?->dateFormat,
                ignoreExtract: $attr->ignoreExtract ?? false,
                hydratable: $hydratable,
            );
        }

        foreach ($constructorParams as $paramName => $param) {
            if (!isset($properties[$paramName]) && !$param->isDefaultValueAvailable() && !$param->isVariadic()) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Required constructor parameter "$%s" of %s has no matching public property.',
                        $paramName,
                        $className,
                    ),
                );
            }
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
        /** @var array<non-empty-string, true> $files */
        $files = [];
        /** @var array<class-string, true> $visitedTraits */
        $visitedTraits = [];

        $current = $refClass;
        while ($current !== false) {
            if ($file = $current->getFileName()) {
                $files[$file] = true;
            }
            foreach ($current->getTraits() as $trait) {
                $this->collectTraitSourceFiles($trait, $files, $visitedTraits);
            }
            $current = $current->getParentClass();
        }

        return array_keys($files);
    }

    /**
     * @param ReflectionClass<object> $trait
     * @param array<non-empty-string, true> $files
     * @param array<class-string, true> $visitedTraits
     */
    private function collectTraitSourceFiles(
        ReflectionClass $trait,
        array &$files,
        array &$visitedTraits,
    ): void {
        $traitName = $trait->getName();
        if (isset($visitedTraits[$traitName])) {
            return;
        }
        $visitedTraits[$traitName] = true;

        if ($traitFile = $trait->getFileName()) {
            $files[$traitFile] = true;
        }

        foreach ($trait->getTraits() as $nestedTrait) {
            $this->collectTraitSourceFiles($nestedTrait, $files, $visitedTraits);
        }
    }

    /**
     * Resolve effective hydration/validation types and nullability, tightening
     * against a non-promoted constructor parameter when it declares a narrower type.
     *
     * @param ReflectionType|null $propType
     * @param ReflectionParameter|null $param
     * @param ReflectionProperty $prop
     * @param ReflectionClass<object> $refClass
     * @return array{0: list<TypeCandidate>, 1: bool}
     * @throws InvalidArgumentException
     */
    private function resolvePropertyTypes(
        ?ReflectionType $propType,
        ?ReflectionParameter $param,
        ReflectionProperty $prop,
        ReflectionClass $refClass,
    ): array {
        $propTypes = $this->extractTypes($propType, $prop, $refClass);
        $allowsNull = $propType?->allowsNull() ?? true;

        if (!$param instanceof ReflectionParameter || $param->isPromoted()) {
            return [$propTypes, $allowsNull];
        }

        $paramType = $param->getType();
        if ($paramType === null) {
            return [$propTypes, $allowsNull];
        }

        $paramTypes = $this->extractTypes($paramType, $prop, $refClass);
        $allowsNull = $allowsNull && $paramType->allowsNull();

        if ($propTypes === []) {
            return [$paramTypes, $allowsNull];
        }

        if ($paramTypes === []) {
            return [$propTypes, $allowsNull];
        }

        $paramTypeNames = [];
        foreach ($paramTypes as $candidate) {
            $paramTypeNames[strtolower($candidate->name)] = true;
        }

        $intersection = array_values(array_filter(
            $propTypes,
            static fn(TypeCandidate $candidate): bool => isset($paramTypeNames[strtolower($candidate->name)]),
        ));

        return [$intersection !== [] ? $intersection : $paramTypes, $allowsNull];
    }

    /**
     * @param ReflectionType|null $type
     * @param ReflectionProperty $prop
     * @param ReflectionClass<object> $refClass
     * @return list<TypeCandidate>
     * @throws InvalidArgumentException
     */
    private function extractTypes(
        ?ReflectionType $type,
        ReflectionProperty $prop,
        ReflectionClass $refClass,
    ): array {
        if ($type instanceof ReflectionIntersectionType) {
            throw new InvalidArgumentException(
                sprintf(
                    'Intersection types are not supported on property %s::$%s.',
                    $prop->getDeclaringClass()->getName(),
                    $prop->getName(),
                ),
            );
        }

        if ($type instanceof ReflectionNamedType) {
            if ($type->getName() === 'null' || $type->getName() === 'mixed') {
                return [];
            }
            return [new TypeCandidate($this->resolveTypeName($type, $prop, $refClass), $type->isBuiltin())];
        }

        if ($type instanceof ReflectionUnionType) {
            $candidates = [];
            foreach ($type->getTypes() as $subType) {
                if (!$subType instanceof ReflectionNamedType) {
                    throw new InvalidArgumentException(
                        sprintf(
                            'Intersection types are not supported on property %s::$%s.',
                            $prop->getDeclaringClass()->getName(),
                            $prop->getName(),
                        ),
                    );
                }

                if ($subType->getName() !== 'null') {
                    $candidates[] = new TypeCandidate(
                        $this->resolveTypeName($subType, $prop, $refClass),
                        $subType->isBuiltin(),
                    );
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

    /**
     * @param ReflectionNamedType $type
     * @param ReflectionProperty $prop
     * @param ReflectionClass<object> $refClass
     * @return string
     * @throws InvalidArgumentException
     */
    private function resolveTypeName(
        ReflectionNamedType $type,
        ReflectionProperty $prop,
        ReflectionClass $refClass,
    ): string {
        $name = $type->getName();
        if ($type->isBuiltin()) {
            return $name;
        }

        return match (strtolower($name)) {
            'self' => $prop->getDeclaringClass()->getName(),
            'static' => $refClass->getName(),
            'parent' => $this->resolveParentTypeName($prop),
            default => $name,
        };
    }

    /**
     * @param ReflectionProperty $prop
     * @return string
     * @throws InvalidArgumentException
     */
    private function resolveParentTypeName(ReflectionProperty $prop): string
    {
        $declaringClass = $prop->getDeclaringClass();
        $parentClass = $declaringClass->getParentClass();
        if ($parentClass === false) {
            throw new InvalidArgumentException(
                sprintf(
                    'Cannot resolve "parent" type on property %s::$%s because class %s has no parent.',
                    $declaringClass->getName(),
                    $prop->getName(),
                    $declaringClass->getName(),
                ),
            );
        }

        return $parentClass->getName();
    }
}

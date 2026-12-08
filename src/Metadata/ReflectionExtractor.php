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

            if ($param === null && ($prop->isPrivateSet() || $prop->isProtectedSet())) {
                continue;
            }

            $attr = ($prop->getAttributes(MapFrom::class)[0] ?? $param?->getAttributes(MapFrom::class)[0] ?? null)
                ?->newInstance();

            $type = $prop->getType();

            if ($param instanceof ReflectionParameter) {
                $hasDefault = $param->isDefaultValueAvailable();
                $defaultValue = $hasDefault ? $param->getDefaultValue() : null;
            } else {
                $hasDefault = $prop->hasDefaultValue();
                $defaultValue = $hasDefault ? $prop->getDefaultValue() : null;
            }

            $properties[$name] = new PropertyBlueprint(
                name: $name,
                sourceKey: $attr->source ?? $name,
                types: $this->extractTypes($type, $prop, $refClass),
                allowsNull: $type?->allowsNull() ?? true,
                hasDefault: $hasDefault,
                defaultValue: $defaultValue,
                inConstructor: $param !== null,
                pipeline: $attr?->pipeline,
                normalize: $attr?->normalize,
                collectionOf: $attr?->collectionOf,
                dateFormat: $attr?->dateFormat,
                ignoreExtract: $attr->ignoreExtract ?? false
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

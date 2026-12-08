<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Metadata;

use InvalidArgumentException;
use ReflectionClass;

/**
 * @template-covariant T of object
 */
final readonly class ClassBlueprint
{
    /** @var class-string<T> */
    public string $className;

    /**
     * @param class-string<T> $className
     * @param array<string, PropertyBlueprint> $properties
     * @param list<non-empty-string> $sourceFiles Class file, its parents and traits
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        string $className,
        public array $properties,
        public array $sourceFiles = [],
    ) {
        $normalizedClassName = ltrim($className, '\\');

        if (!class_exists($normalizedClassName) || enum_exists($normalizedClassName)) {
            throw new InvalidArgumentException(
                sprintf('ClassBlueprint::$className "%s" must be an existing class name.', $className),
            );
        }

        $refClass = new ReflectionClass($normalizedClassName);
        if ($refClass->isAbstract()) {
            throw new InvalidArgumentException(
                sprintf('ClassBlueprint::$className "%s" cannot be an abstract class.', $normalizedClassName),
            );
        }

        $constructor = $refClass->getConstructor();
        if ($constructor !== null && !$constructor->isPublic()) {
            throw new InvalidArgumentException(
                sprintf('ClassBlueprint::$className "%s" must have a public constructor.', $normalizedClassName),
            );
        }

        /** @var class-string<T> $normalizedClassName */
        $this->className = $normalizedClassName;

        $extractKeys = [];
        foreach ($this->properties as $key => $property) {
            if ($key !== $property->name) {
                throw new InvalidArgumentException(
                    sprintf(
                        'ClassBlueprint::$properties key "%s" must match PropertyBlueprint::$name "%s" in %s.',
                        $key,
                        $property->name,
                        $this->className,
                    ),
                );
            }

            if ($property->ignoreExtract) {
                continue;
            }

            if (isset($extractKeys[$property->sourceKey])) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Duplicate extract source key "%s" in %s (properties "%s" and "%s").',
                        $property->sourceKey,
                        $this->className,
                        $extractKeys[$property->sourceKey],
                        $property->name,
                    ),
                );
            }

            $extractKeys[$property->sourceKey] = $property->name;
        }

        $expectedIndex = 0;
        foreach ($this->sourceFiles as $index => $sourceFile) {
            if ($index !== $expectedIndex) {
                throw new InvalidArgumentException('ClassBlueprint::$sourceFiles must be a list of file paths.');
            }
            $expectedIndex++;

            if (trim($sourceFile) === '') {
                throw new InvalidArgumentException('ClassBlueprint::$sourceFiles cannot contain empty paths.');
            }
        }
    }
}

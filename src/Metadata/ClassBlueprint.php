<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Metadata;

use InvalidArgumentException;

/**
 * @template-covariant T of object
 */
final readonly class ClassBlueprint
{
    /**
     * @param class-string<T> $className
     * @param array<string, PropertyBlueprint> $properties
     * @param list<non-empty-string> $sourceFiles Class file, its parents and traits
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $className,
        public array $properties,
        public array $sourceFiles = [],
    ) {
        if (!class_exists($this->className) || enum_exists($this->className)) {
            throw new InvalidArgumentException(
                sprintf('ClassBlueprint::$className "%s" must be an existing class name.', $this->className),
            );
        }

        $extractKeys = [];
        foreach ($this->properties as $property) {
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

        foreach ($this->sourceFiles as $sourceFile) {
            if (trim($sourceFile) === '') {
                throw new InvalidArgumentException('ClassBlueprint::$sourceFiles cannot contain empty paths.');
            }
        }
    }
}

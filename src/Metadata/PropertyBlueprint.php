<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Metadata;

use Closure;
use InvalidArgumentException;
use ReflectionClass;

final readonly class PropertyBlueprint
{
    private const string IDENTIFIER_PATTERN = '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/';

    /**
     * @param string $name
     * @param string $sourceKey
     * @param list<TypeCandidate> $types
     * @param bool $allowsNull
     * @param bool $hasDefault
     * @param mixed $defaultValue
     * @param bool $inConstructor Whether the property is initialized via a constructor parameter
     * @param (Closure(never): mixed)|null $pipeline
     * @param (Closure(never): mixed)|null $normalize
     * @param class-string|null $collectionOf
     * @param non-empty-string|null $dateFormat
     * @param bool $ignoreExtract
     * @param bool $hydratable Whether the property can be hydrated/patched from input data
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $name,
        public string $sourceKey,
        public array $types,
        public bool $allowsNull,
        public bool $hasDefault,
        public mixed $defaultValue,
        public bool $inConstructor,
        public ?Closure $pipeline = null,
        public ?Closure $normalize = null,
        public ?string $collectionOf = null,
        public ?string $dateFormat = null,
        public bool $ignoreExtract = false,
        public bool $hydratable = true,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->name) !== 1) {
            throw new InvalidArgumentException(
                sprintf('PropertyBlueprint::$name "%s" must be a valid PHP property identifier.', $this->name),
            );
        }

        if (trim($this->sourceKey) === '') {
            throw new InvalidArgumentException('PropertyBlueprint::$sourceKey cannot be an empty string.');
        }

        $expectedIndex = 0;
        foreach ($this->types as $index => $type) {
            if ($index !== $expectedIndex) {
                throw new InvalidArgumentException('PropertyBlueprint::$types must be a list of TypeCandidate instances.');
            }
            $expectedIndex++;
        }

        if (!$this->hasDefault && $this->defaultValue !== null) {
            throw new InvalidArgumentException('PropertyBlueprint::$defaultValue must be null when $hasDefault is false.');
        }

        if ($this->dateFormat !== null && trim($this->dateFormat) === '') {
            throw new InvalidArgumentException('PropertyBlueprint::$dateFormat cannot be an empty string.');
        }

        if ($this->collectionOf !== null) {
            $normalizedCollectionOf = ltrim($this->collectionOf, '\\');
            if (
                !class_exists($normalizedCollectionOf)
                || enum_exists($normalizedCollectionOf)
                || !(new ReflectionClass($normalizedCollectionOf))->isInstantiable()
            ) {
                throw new InvalidArgumentException(
                    sprintf('PropertyBlueprint::$collectionOf class "%s" must be an existing instantiable DTO class name.', $this->collectionOf),
                );
            }

            if ($this->types !== [] && !$this->acceptsArrayType()) {
                throw new InvalidArgumentException(
                    sprintf('PropertyBlueprint::$collectionOf requires property "%s" to accept array or iterable.', $this->name),
                );
            }
        }

        if ($this->ignoreExtract && $this->normalize !== null) {
            throw new InvalidArgumentException('PropertyBlueprint::$normalize cannot be combined with $ignoreExtract = true.');
        }

        if ($this->collectionOf !== null && $this->dateFormat !== null) {
            throw new InvalidArgumentException('PropertyBlueprint::$collectionOf cannot be combined with $dateFormat.');
        }
    }

    private function acceptsArrayType(): bool
    {
        foreach ($this->types as $type) {
            if ($type->isBuiltin && in_array($type->name, ['array', 'iterable', 'mixed'], true)) {
                return true;
            }
        }

        return false;
    }
}

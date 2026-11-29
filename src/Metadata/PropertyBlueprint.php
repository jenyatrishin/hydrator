<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Metadata;

final readonly class PropertyBlueprint
{
    /**
     * @param string $name
     * @param string $sourceKey
     * @param list<TypeCandidate> $types
     * @param bool $allowsNull
     * @param bool $hasDefault
     * @param mixed $defaultValue
     * @param bool $isPromoted
     * @param \Closure|null $pipeline
     * @param \Closure|null $normalize
     * @param class-string|null $collectionOf
     * @param string|null $dateFormat
     * @param bool $ignoreExtract
     */
    public function __construct(
        public string $name,
        public string $sourceKey,
        public array $types,
        public bool $allowsNull,
        public bool $hasDefault,
        public mixed $defaultValue,
        public bool $isPromoted,
        public ?\Closure $pipeline = null,
        public ?\Closure $normalize = null,
        public ?string $collectionOf = null,
        public ?string $dateFormat = null,
        public bool $ignoreExtract = false
    ) {}
}

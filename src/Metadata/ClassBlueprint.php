<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Metadata;

final readonly class ClassBlueprint
{
    /**
     * @param class-string $className
     * @param array<string, PropertyBlueprint> $properties
     * @param list<string> $sourceFiles CLass file, its parents and traits
     */
    public function __construct(
        public string $className,
        public array $properties,
        public array $sourceFiles = []
    ) {}
}

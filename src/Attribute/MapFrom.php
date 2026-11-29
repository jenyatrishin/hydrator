<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Attribute;

use Attribute;
use Closure;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class MapFrom
{
    /**
     * @param string|null $source Key name for input/output array
     * @param Closure(mixed): mixed|null $pipeline Modification function during hydration
     * @param Closure(mixed): mixed|null $normalize Modification function during export
     * @param class-string|null $collectionOf Dto class name for array
     * @param bool $ignoreExtract Exclude property from export/json result
     * @param string|null $dateFormat Date format
     */
    public function __construct(
        public ?string $source = null,
        public ?Closure $pipeline = null,
        public ?Closure $normalize = null,
        public ?string $collectionOf = null,
        public bool $ignoreExtract = false,
        public ?string $dateFormat = null,
    ) {}
}

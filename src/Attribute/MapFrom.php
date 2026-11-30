<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Attribute;

use Attribute;
use Closure;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class MapFrom
{
    /**
     * @param non-empty-string|null $source Key name for input/output array
     * @param (Closure(never): mixed)|null $pipeline Static function transforming the value during hydration/patching
     * @param (Closure(never): mixed)|null $normalize Static function transforming the value during extraction
     * @param class-string|null $collectionOf DTO class name for iterable elements
     * @param bool $ignoreExtract Exclude property from export/json result
     * @param non-empty-string|null $dateFormat DateTime format for parsing and formatting
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public ?string $source = null,
        public ?Closure $pipeline = null,
        public ?Closure $normalize = null,
        public ?string $collectionOf = null,
        public bool $ignoreExtract = false,
        public ?string $dateFormat = null,
    ) {
        if ($this->source !== null && trim($this->source) === '') {
            throw new InvalidArgumentException('MapFrom::$source cannot be an empty string.');
        }

        if ($this->dateFormat !== null && trim($this->dateFormat) === '') {
            throw new InvalidArgumentException('MapFrom::$dateFormat cannot be an empty string.');
        }

        if ($this->collectionOf !== null && (!class_exists($this->collectionOf) || enum_exists($this->collectionOf))) {
            throw new InvalidArgumentException(
                sprintf('MapFrom::$collectionOf class "%s" must be an existing DTO class name.', $this->collectionOf),
            );
        }

        if ($this->ignoreExtract && $this->normalize !== null) {
            throw new InvalidArgumentException('MapFrom::$normalize cannot be combined with $ignoreExtract = true.');
        }

        if ($this->collectionOf !== null && $this->dateFormat !== null) {
            throw new InvalidArgumentException('MapFrom::$collectionOf cannot be combined with $dateFormat.');
        }
    }
}

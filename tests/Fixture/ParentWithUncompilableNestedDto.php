<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use Jentry\Hydrator\Attribute\MapFrom;

final readonly class ParentWithUncompilableNestedDto
{
    /**
     * @param list<UncompilableNestedDto> $items
     */
    public function __construct(
        public(set) ?UncompilableNestedDto $nested = null,
        #[MapFrom(collectionOf: UncompilableNestedDto::class)]
        public(set) array $items = [],
    ) {
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use Jentry\Hydrator\Attribute\MapFrom;

final readonly class ReadonlyComputedDto
{
    #[MapFrom(source: 'computed_label')]
    public string $computedLabel;

    public string $kind;

    public function __construct(
        public int $id,
        public string $name,
    ) {
        $this->computedLabel = "{$id}:{$name}";
        $this->kind = 'readonly-computed';
    }
}

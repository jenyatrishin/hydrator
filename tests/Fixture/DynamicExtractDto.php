<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

final readonly class DynamicExtractDto
{
    public function __construct(
        public mixed $payload,
        public ?object $extra = null,
        public UnitStatus $unitStatus = UnitStatus::ACTIVE,
    ) {
    }
}

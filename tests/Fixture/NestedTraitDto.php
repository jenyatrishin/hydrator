<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

final class NestedTraitDto
{
    use OuterNestedTrait;

    public function __construct(
        public int $id,
    ) {}
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

final class CyclicNodeDto
{
    public function __construct(
        public string $name,
        public ?self $next = null,
        public ?self $sibling = null,
    ) {
    }
}

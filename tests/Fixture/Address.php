<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

final readonly class Address
{
    public function __construct(
        public int $id,
        public string $street
    ) {
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

abstract class AbstractDto
{
    public function __construct(
        public int $id,
    ) {}
}

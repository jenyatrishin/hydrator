<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use Error;

final class FailingCloneDto
{
    public function __construct(
        public string $name,
    ) {
    }

    public function __clone(): void
    {
        throw new Error('Clone failed');
    }
}

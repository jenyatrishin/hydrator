<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use DateTimeImmutable;

final readonly class ObjectDefaultDto
{
    public function __construct(
        public int $id,
        public DateTimeImmutable $createdAt = new DateTimeImmutable('2025-01-01T00:00:00+00:00'),
    ) {
    }
}

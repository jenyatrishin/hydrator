<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use Jentry\Hydrator\Attribute\MapFrom;

final readonly class TestCustomerDto
{
    public function __construct(
        public(set) int|string $id,
        public(set) string $name,
        #[MapFrom(source: 'created_at')]
        public(set) \DateTimeImmutable $createdAt
    ) {
    }
}

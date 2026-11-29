<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use DateTimeImmutable;
use Jentry\Hydrator\Attribute\MapFrom;

final readonly class UnionExtractDto
{
    public function __construct(
        public(set) int|string $id,
        public(set) AddressType|string|null $status = null,
        public(set) DateTimeImmutable|string|null $scheduledAt = null,
        #[MapFrom(dateFormat: 'Y-m-d')]
        public(set) DateTimeImmutable|string|null $formattedDate = null,
        public(set) Address|string|null $location = null,
        public(set) AddressType|DateTimeImmutable|Address|string|null $flexible = null,
    ) {
    }
}

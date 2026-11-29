<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use DateTimeInterface;
use Jentry\Hydrator\Attribute\MapFrom;

final readonly class DateTimeInterfaceDto
{
    public function __construct(
        public(set) DateTimeInterface $occurredAt,
        #[MapFrom(dateFormat: 'Y-m-d')]
        public(set) DateTimeInterface $scheduledOn,
        public(set) DateTimeInterface|string $flexibleDate,
    ) {
    }
}

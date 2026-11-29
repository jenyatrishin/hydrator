<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use Jentry\Hydrator\Attribute\MapFrom;

final readonly class CustomerName
{
    public function __construct(
        #[MapFrom(source: 'first_name')]
        public(set) string $firstName,
        #[MapFrom(source: 'last_name')]
        public(set) string $lastName
    ) {
    }
}

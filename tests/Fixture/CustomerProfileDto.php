<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use Jentry\Hydrator\Attribute\MapFrom;

final readonly class CustomerProfileDto
{
    /**
     * @param list<Address> $addresses
     */
    public function __construct(
        public(set) int $id,
        public(set) string $name,
        public(set) float $balance = 0.0,
        public(set) bool $active = true,
        public(set) ?string $nickname = null,
        public(set) AddressType $addressType = AddressType::SHIPPING,
        #[MapFrom(source: 'primary_address')]
        public(set) ?Address $primaryAddress = null,
        #[MapFrom(source: 'addresses', collectionOf: Address::class)]
        public(set) array $addresses = [],
        #[MapFrom(source: 'secret_token', ignoreExtract: true)]
        public(set) ?string $secretToken = null,
        #[MapFrom(source: 'registered_at', normalize: static function (\DateTimeImmutable $date): string {return $date->format('Y-m-d');})]// @phpstan-ignore-line
        public(set) ?\DateTimeImmutable $registeredAt = null,
    ) {
    }
}

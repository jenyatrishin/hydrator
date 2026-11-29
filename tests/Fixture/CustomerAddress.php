<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use Jentry\Hydrator\Attribute\MapFrom;

final readonly class CustomerAddress
{
    public function __construct(
        #[MapFrom(pipeline: static function (string $street): string {return ucfirst($street);})]// @phpstan-ignore-line
        public(set) string $street,
        #[MapFrom(pipeline: static function (string $city): string {return mb_convert_case($city, MB_CASE_TITLE, "UTF-8");})]// @phpstan-ignore-line
        public(set) string $city,
    ) {
    }
}

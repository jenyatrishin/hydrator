<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

final readonly class EnumUnionDto
{
    public function __construct(
        public(set) AddressType|int $stringEnumOrInt,
        public(set) Priority|string $intEnumOrString,
        public(set) AddressType|Priority $mixedEnums,
        public(set) Priority $singleIntEnum = Priority::LOW,
    ) {
    }
}

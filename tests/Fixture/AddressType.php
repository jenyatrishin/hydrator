<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

enum AddressType: string
{
    case SHIPPING = 'shipping';
    case BILLING = 'billing';
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use Closure;

final class PrivateCtorFixture
{
    private function __construct(
        public string $value,
    ) {}

    public static function createClosure(): Closure
    {
        return static function (string $v): PrivateCtorFixture {
            return new PrivateCtorFixture($v);
        };
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

trait OuterNestedTrait
{
    use InnerNestedTrait;

    public string $outerField = 'outer';
}

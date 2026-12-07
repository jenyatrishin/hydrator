<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

final class SelfParentChildDto extends SelfParentBaseDto
{
    public ?self $childSelf = null;
    public ?parent $parentRef = null;
    public parent|string|null $parentOrString = null;
}

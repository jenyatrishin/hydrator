<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

class SelfParentBaseDto
{
    public function __construct(
        public ?self $baseSelf = null,
        public self|string|null $baseSelfOrString = null,
    ) {}
}

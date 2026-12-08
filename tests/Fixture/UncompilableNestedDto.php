<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

final class UncompilableNestedDto
{
    public function __construct(
        private string $secret,
    ) {
    }

    public function getSecret(): string
    {
        return $this->secret;
    }
}

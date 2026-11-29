<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

final class NonPromotedDto
{
    public ?string $note = null;
    public string $status = 'draft';

    public function __construct(
        public int $id,
    ) {
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Fixture;

use Jentry\Hydrator\Attribute\MapFrom;

final readonly class NullablePipelineDto
{
    public function __construct(
        #[MapFrom(pipeline: static function (string $value): ?string {
            $trimmed = trim($value);
            return $trimmed === '' ? null : $trimmed;
        })]
        public(set) ?string $nickname = null,
    ) {
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Trait;

/**
 * Trait for DTO in order to avoid patch thru hydrator if values are scalar types
 */
/** @phpstan-ignore trait.unused */
trait PatchTrait
{
    /**
     * @param array<string, mixed> $mutationData
     * @return $this
     */
    public function patch(array $mutationData): static
    {
        return clone($this, $mutationData);
    }
}

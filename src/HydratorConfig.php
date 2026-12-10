<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

final readonly class HydratorConfig
{
    /**
     * @param string $cacheDir
     * @param HydratorMode $mode
     */
    public function __construct(
        public string $cacheDir,
        public HydratorMode $mode = HydratorMode::PROD
    ) {
    }
}

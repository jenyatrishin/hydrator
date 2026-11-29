<?php
declare(strict_types=1);

namespace Jentry\Hydrator;

enum HydratorMode: int
{
    case DEV = 1;
    case PROD = 2;
    case TEST = 3;

    /**
     * @param HydratorMode $mode
     * @return bool
     */
    public static function shouldReload(HydratorMode $mode): bool
    {
        return match ($mode) {
            HydratorMode::DEV => true,
            HydratorMode::PROD => false,
            HydratorMode::TEST => true
        };
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Exception;

use RuntimeException;

final class HydrationException extends RuntimeException
{
    /**
     * @param array<string, string> $errors Errors map [key_path => message]
     * @param \Throwable|null $previousException
     */
    public function __construct(
        public readonly array $errors,
        public readonly ?\Throwable $previousException = null
    ) {
        $summary = implode('; ', array_map(
            static fn(string $field, string $msg): string => "$field: $msg",
            array_keys($errors),
            array_values($errors),
        ));

        parent::__construct("Hydration failed: {$summary}", 0, $previousException);
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Exception;

use RuntimeException;
use Throwable;

final class CompilationException extends RuntimeException
{
    /**
     * @param class-string $className
     * @param string $message
     * @param Throwable|null $previous
     */
    public function __construct(
        public readonly string $className,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Failed to compile hydrator for "%s": %s', $className, $message),
            0,
            $previous,
        );
    }
}

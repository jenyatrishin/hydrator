<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Metadata;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use ReflectionClass;

final readonly class TypeCandidate
{
    private const array BUILTIN_TYPES = [
        'int',
        'float',
        'bool',
        'string',
        'array',
        'object',
        'iterable',
        'callable',
        'mixed',
        'null',
        'false',
        'true',
        'void',
        'never',
    ];

    /**
     * @param string $name
     * @param bool $isBuiltin
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $name,
        public bool $isBuiltin,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('TypeCandidate::$name cannot be empty.');
        }

        $isKnownBuiltin = in_array(strtolower($name), self::BUILTIN_TYPES, true);

        if ($isKnownBuiltin && !$this->isBuiltin) {
            throw new InvalidArgumentException(
                sprintf('TypeCandidate "%s" is a built-in type and must have $isBuiltin = true.', $name),
            );
        }

        if (!$isKnownBuiltin && $this->isBuiltin) {
            throw new InvalidArgumentException(
                sprintf('TypeCandidate "%s" is not a built-in type and must have $isBuiltin = false.', $name),
            );
        }
    }

    /**
     * @return bool
     */
    public function isEnum(): bool
    {
        return !$this->isBuiltin && is_subclass_of($this->name, BackedEnum::class);
    }

    /**
     * @return bool
     */
    public function isUnitEnum(): bool
    {
        return !$this->isBuiltin && !$this->isEnum() && enum_exists($this->name);
    }

    /**
     * @return bool
     */
    public function isDateTime(): bool
    {
        return !$this->isBuiltin && is_a($this->name, DateTimeInterface::class, true);
    }

    /**
     * @return bool
     */
    public function isDto(): bool
    {
        if (
            $this->isBuiltin
            || $this->isEnum()
            || enum_exists($this->name)
            || $this->isDateTime()
            || !class_exists($this->name)
        ) {
            return false;
        }

        $ref = new ReflectionClass($this->name);

        return !$ref->isInternal() && $ref->isInstantiable();
    }

    /**
     * Priority for union types
     * @return int
     */
    public function priority(): int
    {
        return match (true) {
            $this->isEnum()     => 10,
            $this->isDateTime() => 20,
            $this->isDto()      => 30,
            $this->name === 'int'   => 40,
            $this->name === 'float' => 41,
            $this->name === 'bool'  => 42,
            $this->name === 'array' => 50,
            $this->name === 'string'=> 60,
            default => 70,
        };
    }
}

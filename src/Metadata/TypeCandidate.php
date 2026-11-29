<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Metadata;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use Jentry\Hydrator\Exception\HydrationException;

final readonly class TypeCandidate
{
    protected const array BUILD_IN_TYPES = [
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
        'never'
    ];

    /**
     * @param string $name
     * @param bool $isBuiltin
     */
    public function __construct(
        public string $name,
        public bool $isBuiltin,
    ) {
        if (in_array($name, self::BUILD_IN_TYPES) && !$this->isBuiltin) {
            throw new HydrationException(['Type candidate init error' => "Type candidate '$name' is not built in"]);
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
    public function isDateTime(): bool
    {
        return !$this->isBuiltin && is_a($this->name, DateTimeInterface::class, true);
    }

    /**
     * @return bool
     */
    public function isDto(): bool
    {
        return !$this->isBuiltin
            && !$this->isEnum()
            && !$this->isDateTime()
            && class_exists($this->name);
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

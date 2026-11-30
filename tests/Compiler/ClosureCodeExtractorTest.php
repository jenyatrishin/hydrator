<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Compiler;

use Closure;
use DateTimeImmutable;
use Jentry\Hydrator\Attribute\MapFrom;
use Jentry\Hydrator\Compiler\ClosureCodeExtractor;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\AddressType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ClosureCodeExtractor::class)]
final class ClosureCodeExtractorTest extends TestCase
{
    public static function normalizeSample(string $value): string
    {
        return trim($value);
    }

    private static function privateNormalize(string $value): string
    {
        return trim($value);
    }

    private function instanceNormalize(string $value): string
    {
        return trim($value);
    }

    private static function makeUnboundNonStaticClosure(): Closure
    {
        return function (string $value): string {
            return trim($value);
        };
    }

    public function testExtractsStandaloneStaticFunction(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $value): string {
            return trim($value);
        };

        $code = $extractor->extract($closure);

        self::assertSame("(static function (string \$value): string {\n            return trim(\$value);\n        })", $code);
    }

    public function testExtractsPositionalAttributeClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $attr = new MapFrom('name', static function (string $v): string { return trim($v); });
        self::assertNotNull($attr->pipeline);

        $code = $extractor->extract($attr->pipeline, 'pipeline');

        self::assertSame('(static function (string $v): string { return trim($v); })', $code);
    }

    public function testExtractsSameLinePipelineAndNormalizeSeparately(): void
    {
        $extractor = new ClosureCodeExtractor();
        $attr = new MapFrom(pipeline: static function (string $v): string { return trim($v); }, normalize: static function (string $v): string { return strtoupper($v); });
        self::assertNotNull($attr->pipeline);
        self::assertNotNull($attr->normalize);

        self::assertSame(
            '(static function (string $v): string { return trim($v); })',
            $extractor->extract($attr->pipeline, 'pipeline'),
        );
        self::assertSame(
            '(static function (string $v): string { return strtoupper($v); })',
            $extractor->extract($attr->normalize, 'normalize'),
        );
    }

    public function testRejectsStaticArrowFunction(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static fn(string $v): string => trim($v);

        $this->expectException(RuntimeException::class);
        $extractor->extract($closure);
    }

    public function testRejectsArrowFunctionOnSameLineAsStaticFunction(): void
    {
        $extractor = new ClosureCodeExtractor();
        $attr = new MapFrom(pipeline: static function (string $v): string { return trim($v); }, normalize: static fn(string $v): string => strtoupper($v));
        self::assertNotNull($attr->normalize);

        $this->expectException(RuntimeException::class);
        $extractor->extract($attr->normalize, 'normalize');
    }

    public function testExtractsInternalFirstClassCallable(): void
    {
        $extractor = new ClosureCodeExtractor();

        self::assertSame('(\trim(...))', $extractor->extract(trim(...)));
    }

    public function testExtractsPublicStaticMethodFirstClassCallable(): void
    {
        $extractor = new ClosureCodeExtractor();

        self::assertSame(
            '(\\Jentry\\Hydrator\\Tests\\Compiler\\ClosureCodeExtractorTest::normalizeSample(...))',
            $extractor->extract(self::normalizeSample(...)),
        );
    }

    public function testRejectsPrivateStaticMethodFirstClassCallable(): void
    {
        $extractor = new ClosureCodeExtractor();

        $this->expectException(RuntimeException::class);
        $extractor->extract(self::privateNormalize(...));
    }

    public function testRejectsInstanceMethodFirstClassCallable(): void
    {
        $extractor = new ClosureCodeExtractor();

        $this->expectException(RuntimeException::class);
        $extractor->extract($this->instanceNormalize(...));
    }

    public function testHandlesCurlyStringInterpolationInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $name): string {
            return "Hello {$name}!";
        };

        $code = $extractor->extract($closure);

        self::assertStringContainsString('return "Hello {$name}!";', $code);
        self::assertStringEndsWith('})', $code);
    }

    public function testResolvesImportedClassesToFqcn(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (DateTimeImmutable $date): string {
            $type = AddressType::BILLING;
            $addr = new Address(1, $date->format('Y-m-d'));
            return $type->value . ':' . $addr->street;
        };

        $code = $extractor->extract($closure);

        self::assertStringContainsString('(\\DateTimeImmutable $date)', $code);
        self::assertStringContainsString('\\Jentry\\Hydrator\\Tests\\Fixture\\AddressType::BILLING', $code);
        self::assertStringContainsString('new \\Jentry\\Hydrator\\Tests\\Fixture\\Address(', $code);
    }

    public function testRejectsBoundNonStaticClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = function (string $v): string {
            return trim($v);
        };

        $this->expectException(RuntimeException::class);
        $extractor->extract($closure);
    }

    public function testRejectsUnboundNonStaticClosure(): void
    {
        $extractor = new ClosureCodeExtractor();

        $this->expectException(RuntimeException::class);
        $extractor->extract(self::makeUnboundNonStaticClosure());
    }

    public function testRejectsClosureWithCapturedVariables(): void
    {
        $extractor = new ClosureCodeExtractor();
        $prefix = 'pre_';
        $closure = static function (string $v) use ($prefix): string {
            return $prefix . $v;
        };

        $this->expectException(RuntimeException::class);
        $extractor->extract($closure);
    }

    public function testRejectsArrowFunctionWithCapturedVariables(): void
    {
        $extractor = new ClosureCodeExtractor();
        $prefix = 'pre_';
        $closure = static fn(string $v): string => $prefix . $v;

        $this->expectException(RuntimeException::class);
        $extractor->extract($closure);
    }

    public function testRejectsZeroParameterClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (): string {
            return 'x';
        };

        $this->expectException(RuntimeException::class);
        $extractor->extract($closure);
    }

    public function testRejectsTwoRequiredParameterClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $a, string $b): string {
            return $a . $b;
        };

        $this->expectException(RuntimeException::class);
        $extractor->extract($closure);
    }

    public function testRejectsAmbiguousSameLineClosuresWithoutNamedArgument(): void
    {
        $extractor = new ClosureCodeExtractor();
        $pair = [static function (string $v): string { return trim($v); }, static function (string $v): string { return strtoupper($v); }];

        $this->expectException(RuntimeException::class);
        $extractor->extract($pair[0]);
    }

    public function testRejectsMagicConstantsInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $v): string {
            return __DIR__ . '/' . $v;
        };

        $this->expectException(RuntimeException::class);
        $extractor->extract($closure);
    }

    public function testRejectsRelativeClassReferenceInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $v): string {
            return self::normalizeSample($v);
        };

        $this->expectException(RuntimeException::class);
        $extractor->extract($closure);
    }
}

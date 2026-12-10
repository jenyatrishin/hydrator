<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Tests\Compiler;

use Closure;
use DateTimeImmutable;
use Jentry\Hydrator\Attribute\MapFrom;
use Jentry\Hydrator\Compiler\ClosureCodeExtractor;
use Jentry\Hydrator\Tests\Fixture\Address;
use Jentry\Hydrator\Tests\Fixture\AddressType;
use Jentry\Hydrator\Tests\Fixture\PrivateCtorFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SensitiveParameter;

#[CoversClass(ClosureCodeExtractor::class)]
final class ClosureCodeExtractorTest extends TestCase
{
    private const string PRIVATE_SUFFIX = '_secret';
    private static string $privatePrefix = 'secret_';
    private string $privateField = 'hidden';
    public private(set) string $privateSetField = 'locked';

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

    private static function pickClosureAfterConstantInTernary(bool $useConst): string|Closure
    {
        return $useConst ? PHP_EOL : static function (string $v): string { return trim($v); };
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

    public function testRewritesTypesInsideNestedClosuresAndArrowFunctions(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (Address $item): array {
            $mapped = array_map(static fn(Address $a): DateTimeImmutable => new DateTimeImmutable($a->street), [$item]);
            return array_map(static function (DateTimeImmutable $d): string {
                return $d->format('Y-m-d');
            }, $mapped);
        };

        $code = $extractor->extract($closure);

        self::assertStringContainsString(
            'static fn(\Jentry\Hydrator\Tests\Fixture\Address $a): \DateTimeImmutable => new \DateTimeImmutable($a->street)',
            $code,
        );
        self::assertStringContainsString(
            'static function (\DateTimeImmutable $d): string',
            $code,
        );
    }

    public function testDoesNotCorruptConstantsInArrayDefaultParameters(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $v, array $flags = [JSON_THROW_ON_ERROR, JSON_UNESCAPED_UNICODE]): string {
            return $flags === [] ? $v : trim($v);
        };

        $code = $extractor->extract($closure);

        self::assertStringContainsString('[JSON_THROW_ON_ERROR, JSON_UNESCAPED_UNICODE]', $code);
        self::assertStringNotContainsString('\\Jentry\\Hydrator\\Tests\\Compiler\\JSON_UNESCAPED_UNICODE', $code);
    }

    public function testResolvesImportedAndNamespaceConstantsInTernaryAndExpressions(): void
    {
        $tmpFile = sys_get_temp_dir() . '/hydrator_const_test_' . bin2hex(random_bytes(8)) . '.php';
        $source = <<<'PHP'
<?php
declare(strict_types=1);
namespace Jentry\Hydrator\Tests\TempConstNs;
use const Jentry\Hydrator\Tests\TempConstNs\LOCAL_TAG as TAG_ALIAS;
if (!defined(__NAMESPACE__ . '\\LOCAL_TAG')) {
    define(__NAMESPACE__ . '\\LOCAL_TAG', 'tag');
}
return static function (string $v): string {
    return $v !== '' ? TAG_ALIAS : LOCAL_TAG;
};
PHP;
        file_put_contents($tmpFile, $source);

        try {
            $closure = require $tmpFile;
            self::assertInstanceOf(Closure::class, $closure);

            $extractor = new ClosureCodeExtractor();
            $code = $extractor->extract($closure);

            self::assertStringContainsString(
                "return \$v !== '' ? \\Jentry\\Hydrator\\Tests\\TempConstNs\\LOCAL_TAG : \\Jentry\\Hydrator\\Tests\\TempConstNs\\LOCAL_TAG;",
                $code,
            );
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testReloadsFileTokensCacheWhenSourceFileChanges(): void
    {
        $tmpFile = sys_get_temp_dir() . '/hydrator_reload_test_' . bin2hex(random_bytes(8)) . '.php';
        $extractor = new ClosureCodeExtractor();

        try {
            file_put_contents(
                $tmpFile,
                "<?php\nreturn static function (string \$v): string { return trim(\$v); };\n",
            );
            $first = require $tmpFile;
            self::assertInstanceOf(Closure::class, $first);
            self::assertSame(
                '(static function (string $v): string { return trim($v); })',
                $extractor->extract($first),
            );

            file_put_contents(
                $tmpFile,
                "<?php\nreturn static function (string \$v): string { return strtoupper(\$v); };\n",
            );
            touch($tmpFile, time() + 2);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($tmpFile, true);
            }

            $second = require $tmpFile;
            self::assertInstanceOf(Closure::class, $second);
            self::assertSame(
                '(static function (string $v): string { return strtoupper($v); })',
                $extractor->extract($second),
            );
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testRejectsAnonymousClassStaticMethodFirstClassCallable(): void
    {
        $anon = new class {
            public static function normalize(string $v): string
            {
                return trim($v);
            }
        };

        $extractor = new ClosureCodeExtractor();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('anonymous class');
        $extractor->extract($anon::normalize(...));
    }

    public function testRejectsPassByReferenceFirstParameter(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string &$v): string {
            return $v;
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('pass-by-reference');
        $extractor->extract($closure);
    }

    public function testExtractsParenthesizedNamedArgumentClosuresOnSameLine(): void
    {
        $extractor = new ClosureCodeExtractor();
        $attr = new MapFrom(pipeline: (static function (string $v): string { return trim($v); }), normalize: (static function (string $v): string { return strtoupper($v); }));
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

    public function testHandlesMultiLineStringEndingOnClosureStartLine(): void
    {
        $extractor = new ClosureCodeExtractor();
        $attr = new MapFrom(source: "multi
line", pipeline: static function (string $v): string { return trim($v); });
        self::assertNotNull($attr->pipeline);

        self::assertSame(
            '(static function (string $v): string { return trim($v); })',
            $extractor->extract($attr->pipeline, 'pipeline'),
        );
    }

    public function testDoesNotConfuseTernaryColonWithNamedArgument(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = self::pickClosureAfterConstantInTernary(false);
        self::assertInstanceOf(Closure::class, $closure);

        self::assertSame(
            '(static function (string $v): string { return trim($v); })',
            $extractor->extract($closure, 'pipeline'),
        );
    }

    public function testAllowsPublicStaticMethodCallInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $v): string {
            return ClosureCodeExtractorTest::normalizeSample($v);
        };

        $code = $extractor->extract($closure);

        self::assertStringContainsString(
            '\\Jentry\\Hydrator\\Tests\\Compiler\\ClosureCodeExtractorTest::normalizeSample($v)',
            $code,
        );
    }

    public function testRejectsPrivateStaticMethodCallInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $v): string {
            return ClosureCodeExtractorTest::privateNormalize($v);
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Non-public method');
        $extractor->extract($closure);
    }

    public function testRejectsPrivateStaticPropertyAccessInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $v): string {
            return ClosureCodeExtractorTest::$privatePrefix . $v;
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Non-public static property');
        $extractor->extract($closure);
    }

    public function testRejectsPrivateClassConstantAccessInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (string $v): string {
            return $v . ClosureCodeExtractorTest::PRIVATE_SUFFIX;
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Non-public constant');
        $extractor->extract($closure);
    }

    public function testRejectsPrivateConstructorInstantiationInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('non-public constructor');
        $extractor->extract(PrivateCtorFixture::createClosure());
    }

    public function testRejectsPrivateInstanceMethodOnTypedParameterInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (ClosureCodeExtractorTest $target): string {
            return $target->instanceNormalize('x');
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Non-public method');
        $extractor->extract($closure);
    }

    public function testRejectsPrivateInstancePropertyOnTypedParameterInsideClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (ClosureCodeExtractorTest $target): string {
            return $target->privateField;
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Non-public property');
        $extractor->extract($closure);
    }

    public function testResolvesSecondAttributeInMultiAttributeListAsClassName(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (#[SensitiveParameter, MapFrom(source: 'x')] string $v): string {
            return $v;
        };

        $code = $extractor->extract($closure);

        self::assertStringContainsString('#[\SensitiveParameter, \Jentry\Hydrator\Attribute\MapFrom(source: \'x\')]', $code);
    }

    public function testRejectsMutationOfPrivateSetPropertyInClosure(): void
    {
        $extractor = new ClosureCodeExtractor();
        $closure = static function (ClosureCodeExtractorTest $target): string {
            $target->privateSetField = 'mutated';
            return $target->privateSetField;
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('non-public set visibility');
        $extractor->extract($closure);
    }

    public function testReportsDisambiguationErrorForMultiplePositionalClosuresOnSameLine(): void
    {
        $extractor = new ClosureCodeExtractor();
        $attr = new MapFrom('name', static function (string $v): string { return trim($v); }, static function (string $v): string { return strtoupper($v); });
        self::assertNotNull($attr->pipeline);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Multiple positional closures');
        $extractor->extract($attr->pipeline, 'pipeline');
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Compiler;

use Closure;
use PhpToken;
use ReflectionFunction;
use RuntimeException;

/**
 * @phpstan-type FileImportContext array{
 *     namespace: string,
 *     classes: array<string, string>,
 *     functions: array<string, string>,
 *     consts: array<string, string>
 * }
 * @phpstan-type ClosureCandidate array{
 *     argName: string|null,
 *     isStatic: bool,
 *     tokens: array<PhpToken>
 * }
 */
final class ClosureCodeExtractor
{
    private const array BUILTIN_TYPES = [
        'int' => true,
        'float' => true,
        'string' => true,
        'bool' => true,
        'array' => true,
        'object' => true,
        'callable' => true,
        'iterable' => true,
        'mixed' => true,
        'null' => true,
        'false' => true,
        'true' => true,
        'void' => true,
        'never' => true,
    ];

    private const array RELATIVE_CLASS_KEYWORDS = [
        'self' => true,
        'parent' => true,
        'static' => true,
    ];

    /**
     * @var array<string, list<string>>
     */
    private array $fileLinesCache = [];

    /**
     * @throws RuntimeException
     */
    public function extract(Closure $closure, ?string $namedArgument = null): string
    {
        $ref = new ReflectionFunction($closure);

        if ($ref->getClosureThis() !== null) {
            throw new RuntimeException('Bound instance closures cannot be extracted for AOT compilation.');
        }

        if ($ref->getClosureUsedVariables() !== []) {
            throw new RuntimeException('Closures with captured variables (use (...)) cannot be extracted for AOT compilation.');
        }

        if ($ref->getNumberOfRequiredParameters() > 1 || ($ref->getNumberOfParameters() === 0 && !$ref->isVariadic())) {
            throw new RuntimeException(
                sprintf(
                    'Closure must accept 1 argument for AOT pipe compilation (got %d required, %d total parameters).',
                    $ref->getNumberOfRequiredParameters(),
                    $ref->getNumberOfParameters(),
                ),
            );
        }

        if (!$ref->isAnonymous()) {
            return $this->extractFirstClassCallable($ref);
        }

        $fileName = $ref->getFileName();
        $startLine = $ref->getStartLine();
        $endLine = $ref->getEndLine();

        if ($fileName === false || $startLine === false || $endLine === false || !is_file($fileName)) {
            throw new RuntimeException('Cannot extract closure from internal or evaled code.');
        }

        $lines = $this->readFileLines($fileName);
        $chunk = implode('', array_slice($lines, $startLine - 1, $endLine - $startLine + 1));

        $candidates = $this->findClosureCandidates($chunk);
        $selected = $this->selectCandidate($candidates, $namedArgument, $fileName, $startLine);

        if (!$selected['isStatic']) {
            throw new RuntimeException(
                "Only static functions (static function (...) { ... }) are supported for AOT compilation in {$fileName}:{$startLine}"
            );
        }

        $importContext = $this->parseImportContext($lines, $startLine);
        $rewritten = $this->rewriteClosureTokens($selected['tokens'], $importContext, $fileName, $startLine);

        return '(' . trim($rewritten) . ')';
    }

    /**
     * @throws RuntimeException
     */
    private function extractFirstClassCallable(ReflectionFunction $ref): string
    {
        $calledClass = $ref->getClosureCalledClass();
        if ($calledClass !== null) {
            $rawName = $ref->getShortName();
            $pos = strrpos($rawName, '::');
            $methodName = $pos === false ? $rawName : substr($rawName, $pos + 2);

            if (!$calledClass->hasMethod($methodName)) {
                throw new RuntimeException(
                    "Cannot resolve method {$calledClass->getName()}::{$methodName} for AOT compilation."
                );
            }

            $method = $calledClass->getMethod($methodName);
            if (!$method->isStatic() || !$method->isPublic()) {
                throw new RuntimeException(
                    "Only public static method callables are supported for AOT compilation: {$calledClass->getName()}::{$methodName}"
                );
            }

            return '(\\' . ltrim($calledClass->getName(), '\\') . '::' . $methodName . '(...))';
        }

        $funcName = ltrim($ref->getName(), '\\');
        if ($funcName === '' || str_contains($funcName, '{closure')) {
            throw new RuntimeException('Cannot extract unnamed callable for AOT compilation.');
        }

        return '(\\' . $funcName . '(...))';
    }

    /**
     * @return list<string>
     * @throws RuntimeException
     */
    private function readFileLines(string $fileName): array
    {
        if (isset($this->fileLinesCache[$fileName])) {
            return $this->fileLinesCache[$fileName];
        }

        $lines = @file($fileName);
        if ($lines === false) {
            throw new RuntimeException("Cannot read file {$fileName}");
        }

        return $this->fileLinesCache[$fileName] = $lines;
    }

    /**
     * @return array<ClosureCandidate>
     */
    private function findClosureCandidates(string $snippet): array
    {
        $tokens = PhpToken::tokenize('<?php ' . $snippet);
        $count = count($tokens);
        $candidates = [];

        for ($i = 1; $i < $count; $i++) {
            $token = $tokens[$i];

            $isStatic = false;
            $startIndex = $i;
            $keywordIndex = $i;

            if ($token->is(T_STATIC)) {
                $nextIndex = $this->findNextSignificantIndex($tokens, $i + 1);
                if ($nextIndex === null || !$tokens[$nextIndex]->is(T_FUNCTION)) {
                    continue;
                }
                $isStatic = true;
                $keywordIndex = $nextIndex;
            } elseif (!$token->is(T_FUNCTION)) {
                continue;
            }

            $afterKeyword = $this->findNextSignificantIndex($tokens, $keywordIndex + 1);
            if ($afterKeyword !== null && $tokens[$afterKeyword]->text === '&') {
                $afterKeyword = $this->findNextSignificantIndex($tokens, $afterKeyword + 1);
            }
            if ($afterKeyword === null || $tokens[$afterKeyword]->text !== '(') {
                continue;
            }

            $endIndex = $this->findFunctionEndIndex($tokens, $keywordIndex);
            if ($endIndex === null) {
                continue;
            }

            $candidates[] = [
                'argName' => $this->detectNamedArgument($tokens, $startIndex),
                'isStatic' => $isStatic,
                'tokens' => array_slice($tokens, $startIndex, $endIndex - $startIndex + 1),
            ];

            $i = $endIndex;
        }

        return $candidates;
    }

    /**
     * @param array<ClosureCandidate> $candidates
     * @return ClosureCandidate
     * @throws RuntimeException
     */
    private function selectCandidate(
        array $candidates,
        ?string $namedArgument,
        string $fileName,
        int $startLine,
    ): array {
        if ($candidates === []) {
            throw new RuntimeException(
                "Only static functions (static function (...) { ... }) are supported for AOT compilation in {$fileName}:{$startLine}"
            );
        }

        if ($namedArgument !== null) {
            $matched = [];
            foreach ($candidates as $candidate) {
                if ($candidate['argName'] === $namedArgument) {
                    $matched[] = $candidate;
                }
            }

            if (count($matched) === 1) {
                return $matched[0];
            }

            if (count($matched) > 1) {
                throw new RuntimeException(
                    "Multiple closures for argument '{$namedArgument}' found on {$fileName}:{$startLine}; cannot disambiguate for AOT compilation."
                );
            }

            if (count($candidates) === 1 && $candidates[0]['argName'] === null) {
                return $candidates[0];
            }

            throw new RuntimeException(
                "Only static functions (static function (...) { ... }) are supported for AOT compilation in {$fileName}:{$startLine}"
            );
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        throw new RuntimeException(
            "Multiple closures found on {$fileName}:{$startLine}; cannot disambiguate for AOT compilation. Place each closure on its own line or use named arguments."
        );
    }

    /**
     * @param array<PhpToken> $tokens
     */
    private function detectNamedArgument(array $tokens, int $closureStartIndex): ?string
    {
        $colonIndex = $this->findPrevSignificantIndex($tokens, $closureStartIndex - 1);
        if ($colonIndex === null || $tokens[$colonIndex]->text !== ':') {
            return null;
        }

        $nameIndex = $this->findPrevSignificantIndex($tokens, $colonIndex - 1);
        if ($nameIndex === null || !$tokens[$nameIndex]->is(T_STRING)) {
            return null;
        }

        return $tokens[$nameIndex]->text;
    }

    /**
     * @param array<PhpToken> $tokens
     */
    private function findFunctionEndIndex(array $tokens, int $keywordIndex): ?int
    {
        $count = count($tokens);
        $parenDepth = 0;
        $seenParams = false;
        $braceDepth = 0;
        $seenBody = false;

        for ($i = $keywordIndex + 1; $i < $count; $i++) {
            $token = $tokens[$i];

            if (!$seenBody) {
                if ($token->text === '(') {
                    $parenDepth++;
                    $seenParams = true;
                } elseif ($token->text === ')' && $parenDepth > 0) {
                    $parenDepth--;
                } elseif ($seenParams && $parenDepth === 0 && $token->text === '{') {
                    $braceDepth = 1;
                    $seenBody = true;
                }
                continue;
            }

            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $braceDepth++;
            } elseif ($token->text === '}') {
                $braceDepth--;
                if ($braceDepth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $lines
     * @return FileImportContext
     */
    private function parseImportContext(array $lines, int $upToLine): array
    {
        $prefix = implode('', array_slice($lines, 0, max(0, $upToLine - 1)));
        $tokens = PhpToken::tokenize($prefix);
        $count = count($tokens);

        $namespace = '';
        $classes = [];
        $functions = [];
        $consts = [];

        $braceDepth = 0;
        $classLikeDepths = [];
        $pendingClassLike = false;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $prev = $this->findPrevSignificantIndex($tokens, $i - 1);
                if ($prev === null || !$tokens[$prev]->is(T_DOUBLE_COLON)) {
                    $pendingClassLike = true;
                }
                continue;
            }

            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $braceDepth++;
                if ($pendingClassLike) {
                    $classLikeDepths[$braceDepth] = true;
                    $pendingClassLike = false;
                }
                continue;
            }

            if ($token->text === '}') {
                unset($classLikeDepths[$braceDepth]);
                if ($braceDepth > 0) {
                    $braceDepth--;
                }
                continue;
            }

            if ($classLikeDepths !== []) {
                continue;
            }

            if ($token->is(T_NAMESPACE)) {
                $next = $this->findNextSignificantIndex($tokens, $i + 1);
                if ($next !== null && $tokens[$next]->is([T_STRING, T_NAME_QUALIFIED])) {
                    $namespace = ltrim($tokens[$next]->text, '\\');
                    $classes = [];
                    $functions = [];
                    $consts = [];
                    $i = $next;
                } elseif ($next !== null && $tokens[$next]->text === '{') {
                    $namespace = '';
                    $classes = [];
                    $functions = [];
                    $consts = [];
                }
                continue;
            }

            if ($token->is(T_USE)) {
                $next = $this->findNextSignificantIndex($tokens, $i + 1);
                if ($next === null || $tokens[$next]->text === '(') {
                    continue;
                }

                $endIdx = $this->parseUseStatement($tokens, $next, $classes, $functions, $consts);
                $i = $endIdx;
            }
        }

        return [
            'namespace' => $namespace,
            'classes' => $classes,
            'functions' => $functions,
            'consts' => $consts,
        ];
    }

    /**
     * @param array<PhpToken> $tokens
     * @param array<string, string> $classes
     * @param array<string, string> $functions
     * @param array<string, string> $consts
     */
    private function parseUseStatement(
        array $tokens,
        int $startIndex,
        array &$classes,
        array &$functions,
        array &$consts,
    ): int {
        $count = count($tokens);
        $idx = $startIndex;
        $baseKind = 'class';

        if ($tokens[$idx]->is(T_FUNCTION)) {
            $baseKind = 'function';
            $nextIdx = $this->findNextSignificantIndex($tokens, $idx + 1);
            if ($nextIdx === null) {
                return $count - 1;
            }
            $idx = $nextIdx;
        } elseif ($tokens[$idx]->is(T_CONST)) {
            $baseKind = 'const';
            $nextIdx = $this->findNextSignificantIndex($tokens, $idx + 1);
            if ($nextIdx === null) {
                return $count - 1;
            }
            $idx = $nextIdx;
        }

        $groupPrefix = '';
        $inGroup = false;
        $currentKind = $baseKind;
        $currentName = '';
        $currentAlias = null;
        $expectAlias = false;

        for (; $idx < $count; $idx++) {
            $token = $tokens[$idx];

            if ($token->isIgnorable()) {
                continue;
            }

            if ($token->text === '{') {
                $groupPrefix = ltrim($currentName, '\\');
                $currentName = '';
                $currentAlias = null;
                $expectAlias = false;
                $inGroup = true;
                continue;
            }

            if ($token->text === ',' || $token->text === '}' || $token->text === ';') {
                if ($currentName !== '') {
                    $fqcn = ltrim(($inGroup ? $groupPrefix : '') . $currentName, '\\');
                    $alias = $currentAlias ?? $this->shortName($fqcn);
                    $this->registerImport($currentKind, $alias, $fqcn, $classes, $functions, $consts);
                }

                $currentName = '';
                $currentAlias = null;
                $expectAlias = false;
                $currentKind = $baseKind;

                if ($token->text === '}') {
                    $inGroup = false;
                    $groupPrefix = '';
                }

                if ($token->text === ';') {
                    return $idx;
                }
                continue;
            }

            if ($token->is(T_AS)) {
                $expectAlias = true;
                continue;
            }

            if ($expectAlias) {
                $currentAlias = $token->text;
                $expectAlias = false;
                continue;
            }

            if ($inGroup && $currentName === '' && $token->is(T_FUNCTION)) {
                $currentKind = 'function';
                continue;
            }

            if ($inGroup && $currentName === '' && $token->is(T_CONST)) {
                $currentKind = 'const';
                continue;
            }

            $currentName .= $token->text;
        }

        return $count - 1;
    }

    /**
     * @param array<string, string> $classes
     * @param array<string, string> $functions
     * @param array<string, string> $consts
     */
    private function registerImport(
        string $kind,
        string $alias,
        string $fqcn,
        array &$classes,
        array &$functions,
        array &$consts,
    ): void {
        if ($kind === 'function') {
            $functions[strtolower($alias)] = $fqcn;
        } elseif ($kind === 'const') {
            $consts[$alias] = $fqcn;
        } else {
            $classes[strtolower($alias)] = $fqcn;
        }
    }

    /**
     * @param array<PhpToken> $tokens
     * @param FileImportContext $context
     * @throws RuntimeException
     */
    private function rewriteClosureTokens(
        array $tokens,
        array $context,
        string $fileName,
        int $startLine,
    ): string {
        $count = count($tokens);
        $result = '';

        $inSignature = true;
        $sigParenDepth = 0;
        $seenParams = false;
        $inDefaultValue = false;
        $inReturnType = false;
        $inCatch = false;
        $catchParenDepth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is([T_DIR, T_FILE, T_CLASS_C, T_TRAIT_C, T_METHOD_C, T_FUNC_C, T_NS_C, T_LINE])) {
                throw new RuntimeException(
                    "Magic constant {$token->text} is not supported inside AOT-compiled closures in {$fileName}:{$startLine}"
                );
            }

            if ($inSignature) {
                if ($token->text === '(') {
                    $sigParenDepth++;
                    $seenParams = true;
                } elseif ($token->text === ')') {
                    if ($sigParenDepth > 0) {
                        $sigParenDepth--;
                    }
                    if ($sigParenDepth === 0) {
                        $inDefaultValue = false;
                    }
                } elseif ($sigParenDepth === 1 && $token->text === '=') {
                    $inDefaultValue = true;
                } elseif ($sigParenDepth === 1 && $token->text === ',') {
                    $inDefaultValue = false;
                } elseif ($seenParams && $sigParenDepth === 0 && $token->text === ':') {
                    $inReturnType = true;
                } elseif ($seenParams && $sigParenDepth === 0 && $token->text === '{') {
                    $inSignature = false;
                    $inReturnType = false;
                }
            }

            if (!$inSignature) {
                if ($token->is(T_CATCH)) {
                    $inCatch = true;
                    $catchParenDepth = 0;
                } elseif ($inCatch) {
                    if ($token->text === '(') {
                        $catchParenDepth++;
                    } elseif ($token->is(T_VARIABLE) || $token->text === ')') {
                        if ($token->text === ')' && $catchParenDepth > 0) {
                            $catchParenDepth--;
                        }
                        if ($token->is(T_VARIABLE) || $catchParenDepth === 0) {
                            $inCatch = false;
                        }
                    }
                }
            }

            $prevIdx = $this->findPrevSignificantIndex($tokens, $i - 1);
            $nextIdx = $this->findNextSignificantIndex($tokens, $i + 1);
            $prevToken = $prevIdx !== null ? $tokens[$prevIdx] : null;
            $nextToken = $nextIdx !== null ? $tokens[$nextIdx] : null;

            $isClassTypePosition = (
                ($inSignature && $sigParenDepth >= 1 && !$inDefaultValue)
                || $inReturnType
                || ($inCatch && $catchParenDepth === 1)
            );

            $isMemberAccess = $prevToken?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONST, T_FUNCTION]) === true;

            $isRelativeKeyword = !$isMemberAccess
                && ($token->is(T_STRING) || $token->is(T_STATIC))
                && isset(self::RELATIVE_CLASS_KEYWORDS[strtolower($token->text)]);

            if ($isRelativeKeyword) {
                $isLeadingStatic = $i === 0 && $token->is(T_STATIC);
                $isClassReference = !$isLeadingStatic && (
                    $nextToken?->is(T_DOUBLE_COLON) === true
                    || $prevToken?->is([T_NEW, T_INSTANCEOF]) === true
                    || ($isClassTypePosition && !$token->is(T_STATIC))
                    || ($inReturnType && $token->is(T_STATIC))
                );

                if ($isClassReference) {
                    throw new RuntimeException(
                        "Relative class reference '{$token->text}' is not supported inside AOT-compiled closures in {$fileName}:{$startLine}"
                    );
                }
            }

            if ($token->is(T_NAME_RELATIVE)) {
                $relative = substr($token->text, 10);
                $prefix = $context['namespace'] !== '' ? '\\' . $context['namespace'] . '\\' : '\\';
                $result .= $prefix . $relative;
                continue;
            }

            if ($token->is([T_STRING, T_NAME_QUALIFIED])) {
                $lower = strtolower($token->text);

                // Skip member/attribute/named-argument identifiers
                if ($isMemberAccess) {
                    $result .= $token->text;
                    continue;
                }

                // Class reference contexts: type hint, catch, new, instanceof, or Foo::...
                $isClassContext = (
                    $prevToken?->is([T_NEW, T_INSTANCEOF]) === true
                    || $nextToken?->is(T_DOUBLE_COLON) === true
                    || ($isClassTypePosition && $nextToken?->text !== ':')
                );

                if ($isClassContext && !isset(self::BUILTIN_TYPES[$lower]) && !isset(self::RELATIVE_CLASS_KEYWORDS[$lower])) {
                    $result .= $this->resolveClassName($token->text, $context);
                    continue;
                }

                // Standalone function call: foo(...) or Sub\foo(...)
                if ($nextToken?->text === '(' && !$inSignature) {
                    $result .= $this->resolveFunctionName($token->text, $context);
                    continue;
                }

                // Imported constant
                if ($token->is(T_STRING) && $nextToken?->text !== ':' && isset($context['consts'][$token->text])) {
                    $result .= '\\' . $context['consts'][$token->text];
                    continue;
                }
            }

            $result .= $token->text;
        }

        return $result;
    }

    /**
     * @param FileImportContext $context
     */
    private function resolveClassName(string $name, array $context): string
    {
        $parts = explode('\\', $name, 2);
        $firstLower = strtolower($parts[0]);

        if (isset($context['classes'][$firstLower])) {
            $base = $context['classes'][$firstLower];
            return '\\' . $base . (isset($parts[1]) ? '\\' . $parts[1] : '');
        }

        if ($context['namespace'] !== '') {
            return '\\' . $context['namespace'] . '\\' . $name;
        }

        return '\\' . $name;
    }

    /**
     * @param FileImportContext $context
     */
    private function resolveFunctionName(string $name, array $context): string
    {
        if (str_contains($name, '\\')) {
            return $this->resolveClassName($name, $context);
        }

        $lower = strtolower($name);
        if (isset($context['functions'][$lower])) {
            return '\\' . $context['functions'][$lower];
        }

        if ($context['namespace'] !== '' && function_exists($context['namespace'] . '\\' . $name)) {
            return '\\' . $context['namespace'] . '\\' . $name;
        }

        return $name;
    }

    private function shortName(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');
        return $pos === false ? $fqcn : substr($fqcn, $pos + 1);
    }

    /**
     * @param array<PhpToken> $tokens
     */
    private function findNextSignificantIndex(array $tokens, int $start): ?int
    {
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }
        return null;
    }

    /**
     * @param array<PhpToken> $tokens
     */
    private function findPrevSignificantIndex(array $tokens, int $start): ?int
    {
        for ($i = $start; $i >= 0; $i--) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }
        return null;
    }
}

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Compiler;

use Closure;
use PhpToken;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;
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
 *     startIndex: int,
 *     tokens: list<PhpToken>
 * }
 * @phpstan-type SignatureState array{
 *     kind: 'function'|'fn',
 *     parenDepth: int,
 *     bracketDepth: int,
 *     braceDepth: int,
 *     seenParams: bool,
 *     inDefaultValue: bool,
 *     inUseClause: bool,
 *     inReturnType: bool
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

    private const array LITERAL_CONSTANTS = [
        'true' => true,
        'false' => true,
        'null' => true,
    ];

    private const array RELATIVE_CLASS_KEYWORDS = [
        'self' => true,
        'parent' => true,
        'static' => true,
    ];

    private const int MAX_TOKEN_CACHE_FILES = 64;

    /**
     * @var array<string, array{mtime: int, size: int, tokens: array<int, PhpToken>}>
     */
    private array $fileTokensCache = [];

    /**
     * Clear the in-memory tokenized file cache.
     */
    public function clearCache(): void
    {
        $this->fileTokensCache = [];
    }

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

        $params = $ref->getParameters();
        if (isset($params[0]) && $params[0]->isPassedByReference()) {
            throw new RuntimeException('Closures with a pass-by-reference first parameter cannot be extracted for AOT compilation.');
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

        $fileTokens = $this->readFileTokens($fileName);

        $candidates = $this->findClosureCandidates($fileTokens, $startLine, $endLine);
        $selected = $this->selectCandidate($candidates, $namedArgument, $fileName, $startLine);

        if (!$selected['isStatic']) {
            throw new RuntimeException(
                "Only static functions (static function (...) { ... }) are supported for AOT compilation in {$fileName}:{$startLine}"
            );
        }

        $importContext = $this->parseImportContext($fileTokens, $selected['startIndex']);
        $typedParamClasses = $this->extractTypedParamClasses($ref);
        $rewritten = $this->rewriteClosureTokens($selected['tokens'], $importContext, $typedParamClasses, $fileName, $startLine);

        return '(' . trim($rewritten) . ')';
    }

    /**
     * @throws RuntimeException
     */
    private function extractFirstClassCallable(ReflectionFunction $ref): string
    {
        $calledClass = $ref->getClosureCalledClass();
        if ($calledClass !== null) {
            if ($calledClass->isAnonymous()) {
                throw new RuntimeException('Cannot extract first-class callable from an anonymous class for AOT compilation.');
            }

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
     * @return array<int, PhpToken>
     * @throws RuntimeException
     */
    private function readFileTokens(string $fileName): array
    {
        clearstatcache(true, $fileName);
        $mtime = @filemtime($fileName);
        $size = @filesize($fileName);

        if (
            $mtime !== false
            && $size !== false
            && isset($this->fileTokensCache[$fileName])
            && $this->fileTokensCache[$fileName]['mtime'] === $mtime
            && $this->fileTokensCache[$fileName]['size'] === $size
        ) {
            return $this->fileTokensCache[$fileName]['tokens'];
        }

        $source = @file_get_contents($fileName);
        if ($source === false) {
            throw new RuntimeException("Cannot read file {$fileName}");
        }

        /** @var array<int, PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);
        if ($mtime !== false && $size !== false) {
            if (!isset($this->fileTokensCache[$fileName]) && count($this->fileTokensCache) >= self::MAX_TOKEN_CACHE_FILES) {
                $oldestKey = array_key_first($this->fileTokensCache);
                if ($oldestKey !== null) {// @phpstan-ignore-line
                    unset($this->fileTokensCache[$oldestKey]);
                }
            }

            $this->fileTokensCache[$fileName] = [
                'mtime' => $mtime,
                'size' => $size,
                'tokens' => $tokens,
            ];
        }

        return $tokens;
    }

    /**
     * @param array<int, PhpToken> $tokens
     * @return list<ClosureCandidate>
     */
    private function findClosureCandidates(array $tokens, int $startLine, int $endLine): array
    {
        $count = count($tokens);
        $candidates = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->line > $startLine) {
                break;
            }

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
            } elseif ($token->is(T_FUNCTION)) {
                $prevIndex = $this->findPrevSignificantIndex($tokens, $i - 1);
                if ($prevIndex !== null && $tokens[$prevIndex]->is(T_STATIC)) {
                    continue;
                }
            } else {
                continue;
            }

            if ($tokens[$startIndex]->line !== $startLine && $tokens[$keywordIndex]->line !== $startLine) {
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
            if ($endIndex === null || $tokens[$endIndex]->line !== $endLine) {
                continue;
            }

            $candidates[] = [
                'argName' => $this->detectNamedArgument($tokens, $startIndex),
                'isStatic' => $isStatic,
                'startIndex' => $startIndex,
                'tokens' => array_values(array_slice($tokens, $startIndex, $endIndex - $startIndex + 1)), // @phpstan-ignore-line
            ];
        }

        return $candidates;
    }

    /**
     * @param list<ClosureCandidate> $candidates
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

            $allPositional = true;
            foreach ($candidates as $candidate) {
                if ($candidate['argName'] !== null) {
                    $allPositional = false;
                    break;
                }
            }

            if ($allPositional && count($candidates) > 1) {
                throw new RuntimeException(
                    "Multiple positional closures found on {$fileName}:{$startLine}; cannot disambiguate argument '{$namedArgument}' for AOT compilation. Place each closure on its own line or use named arguments."
                );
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
     * @param array<int, PhpToken> $tokens
     */
    private function detectNamedArgument(array $tokens, int $closureStartIndex): ?string
    {
        $idx = $this->findPrevSignificantIndex($tokens, $closureStartIndex - 1);

        // Skip attributes attached directly to the closure: #[Attr(...)] static function (...)
        while ($idx !== null && $tokens[$idx]->text === ']') {
            $attrStart = $this->findMatchingAttributeStart($tokens, $idx);
            if ($attrStart === null) {
                break;
            }
            $idx = $this->findPrevSignificantIndex($tokens, $attrStart - 1);
        }

        // Skip grouping parentheses immediately after named argument colon: pipeline: (static function ...)
        while ($idx !== null && $tokens[$idx]->text === '(') {
            $beforeParen = $this->findPrevSignificantIndex($tokens, $idx - 1);
            if ($beforeParen === null || ($tokens[$beforeParen]->text !== ':' && $tokens[$beforeParen]->text !== '(')) {
                return null;
            }
            $idx = $beforeParen;
        }

        if ($idx === null || $tokens[$idx]->text !== ':') {
            return null;
        }

        $nameIndex = $this->findPrevSignificantIndex($tokens, $idx - 1);
        if ($nameIndex === null || !$tokens[$nameIndex]->is(T_STRING)) {
            return null;
        }

        // A named argument must follow '(' or ',' in an argument list (not '?' in a ternary expression)
        $beforeName = $this->findPrevSignificantIndex($tokens, $nameIndex - 1);
        if ($beforeName === null || ($tokens[$beforeName]->text !== '(' && $tokens[$beforeName]->text !== ',')) {
            return null;
        }

        return $tokens[$nameIndex]->text;
    }

    /**
     * @param array<int, PhpToken> $tokens
     */
    private function findMatchingAttributeStart(array $tokens, int $closingBracketIndex): ?int
    {
        $depth = 0;
        for ($i = $closingBracketIndex; $i >= 0; $i--) {
            if ($tokens[$i]->text === ']') {
                $depth++;
            } elseif ($tokens[$i]->is(T_ATTRIBUTE)) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            } elseif ($tokens[$i]->text === '[') {
                $depth--;
                if ($depth === 0) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, PhpToken> $tokens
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
     * @param array<int, PhpToken> $tokens
     * @return FileImportContext
     */
    private function parseImportContext(array $tokens, int $upToTokenIndex): array
    {
        $limit = min($upToTokenIndex, count($tokens));

        $namespace = '';
        $classes = [];
        $functions = [];
        $consts = [];

        $braceDepth = 0;
        $classLikeDepths = [];
        $namespaceDepth = null;
        $pendingClassLike = false;
        $pendingClassParenDepth = 0;
        $pendingNamespaceBrace = false;

        for ($i = 0; $i < $limit; $i++) {
            $token = $tokens[$i];

            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $prev = $this->findPrevSignificantIndex($tokens, $i - 1);
                if (
                    $prev === null
                    || !$tokens[$prev]->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION, T_CONST])
                ) {
                    $pendingClassLike = true;
                    $pendingClassParenDepth = 0;
                }
                continue;
            }

            if ($pendingClassLike) {
                if ($token->text === '(') {
                    $pendingClassParenDepth++;
                } elseif ($token->text === ')' && $pendingClassParenDepth > 0) {
                    $pendingClassParenDepth--;
                } elseif ($token->text === ';' && $pendingClassParenDepth === 0) {
                    $pendingClassLike = false;
                }
            }

            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $braceDepth++;
                if ($pendingClassLike && $pendingClassParenDepth === 0) {
                    $classLikeDepths[$braceDepth] = true;
                    $pendingClassLike = false;
                } elseif ($pendingNamespaceBrace) {
                    $namespaceDepth = $braceDepth;
                    $pendingNamespaceBrace = false;
                }
                continue;
            }

            if ($token->text === '}') {
                unset($classLikeDepths[$braceDepth]);
                if ($namespaceDepth === $braceDepth) {
                    $namespaceDepth = null;
                    $namespace = '';
                    $classes = [];
                    $functions = [];
                    $consts = [];
                }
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
                if ($next !== null && $next < $limit && $tokens[$next]->is([T_STRING, T_NAME_QUALIFIED])) {
                    $namespace = ltrim($tokens[$next]->text, '\\');
                    $classes = [];
                    $functions = [];
                    $consts = [];
                    $afterName = $this->findNextSignificantIndex($tokens, $next + 1);
                    $pendingNamespaceBrace = $afterName !== null && $afterName < $limit && $tokens[$afterName]->text === '{';
                    $i = $next;
                } elseif ($next !== null && $next < $limit && $tokens[$next]->text === '{') {
                    $namespace = '';
                    $classes = [];
                    $functions = [];
                    $consts = [];
                    $pendingNamespaceBrace = true;
                }
                continue;
            }

            if ($token->is(T_USE)) {
                $next = $this->findNextSignificantIndex($tokens, $i + 1);
                if ($next === null || $next >= $limit || $tokens[$next]->text === '(') {
                    continue;
                }

                $endIdx = $this->parseUseStatement($tokens, $next, $limit, $classes, $functions, $consts);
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
     * @param array<int, PhpToken> $tokens
     * @param array<string, string> $classes
     * @param array<string, string> $functions
     * @param array<string, string> $consts
     */
    private function parseUseStatement(
        array $tokens,
        int $startIndex,
        int $limit,
        array &$classes,
        array &$functions,
        array &$consts,
    ): int {
        $idx = $startIndex;
        $baseKind = 'class';

        if ($tokens[$idx]->is(T_FUNCTION)) {
            $baseKind = 'function';
            $nextIdx = $this->findNextSignificantIndex($tokens, $idx + 1);
            if ($nextIdx === null || $nextIdx >= $limit) {
                return $limit - 1;
            }
            $idx = $nextIdx;
        } elseif ($tokens[$idx]->is(T_CONST)) {
            $baseKind = 'const';
            $nextIdx = $this->findNextSignificantIndex($tokens, $idx + 1);
            if ($nextIdx === null || $nextIdx >= $limit) {
                return $limit - 1;
            }
            $idx = $nextIdx;
        }

        $groupPrefix = '';
        $inGroup = false;
        $currentKind = $baseKind;
        $currentName = '';
        $currentAlias = null;
        $expectAlias = false;

        for (; $idx < $limit; $idx++) {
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

        return $limit - 1;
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
     * @param list<PhpToken> $tokens
     * @param FileImportContext $context
     * @param array<string, ReflectionClass<object>> $typedParamClasses
     * @throws RuntimeException
     */
    private function rewriteClosureTokens(
        array $tokens,
        array $context,
        array $typedParamClasses,
        string $fileName,
        int $startLine,
    ): string {
        $count = count($tokens);
        $result = '';

        /** @var list<SignatureState> $sigStack */
        $sigStack = [];
        /** @var list<array{bracketDepth: int, parenDepth: int}> $attrStack */
        $attrStack = [];
        $inCatch = false;
        $catchParenDepth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is([T_DIR, T_FILE, T_CLASS_C, T_TRAIT_C, T_METHOD_C, T_FUNC_C, T_NS_C, T_LINE])) {
                throw new RuntimeException(
                    "Magic constant {$token->text} is not supported inside AOT-compiled closures in {$fileName}:{$startLine}"
                );
            }

            $prevIdx = $this->findPrevSignificantIndex($tokens, $i - 1);
            $nextIdx = $this->findNextSignificantIndex($tokens, $i + 1);
            $prevToken = $prevIdx !== null ? $tokens[$prevIdx] : null;
            $nextToken = $nextIdx !== null ? $tokens[$nextIdx] : null;

            $isMemberAccess = $prevToken?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONST, T_FUNCTION, T_GOTO]) === true;

            if (!$isMemberAccess && ($token->is(T_FUNCTION) || $token->is(T_FN))) {
                $sigStack[] = [
                    'kind' => $token->is(T_FN) ? 'fn' : 'function',
                    'parenDepth' => 0,
                    'bracketDepth' => 0,
                    'braceDepth' => 0,
                    'seenParams' => false,
                    'inDefaultValue' => false,
                    'inUseClause' => false,
                    'inReturnType' => false,
                ];
            } elseif ($sigStack !== []) {
                $topIdx = array_key_last($sigStack);
                $sig = &$sigStack[$topIdx];

                if ($sig['inUseClause']) {
                    if ($token->text === '(') {
                        $sig['parenDepth']++;
                    } elseif ($token->text === ')') {
                        if ($sig['parenDepth'] > 0) {
                            $sig['parenDepth']--;
                        }
                        if ($sig['parenDepth'] === 0) {
                            $sig['inUseClause'] = false;
                        }
                    }
                } elseif ($token->text === '(') {
                    $sig['parenDepth']++;
                    $sig['seenParams'] = true;
                } elseif ($token->text === ')') {
                    if ($sig['parenDepth'] > 0) {
                        $sig['parenDepth']--;
                    }
                    if ($sig['parenDepth'] === 0) {
                        $sig['inDefaultValue'] = false;
                    }
                } elseif ($token->text === '[' || $token->is(T_ATTRIBUTE)) {
                    $sig['bracketDepth']++;
                } elseif ($token->text === ']') {
                    if ($sig['bracketDepth'] > 0) {
                        $sig['bracketDepth']--;
                    }
                } elseif ($sig['parenDepth'] === 1 && $sig['bracketDepth'] === 0 && $sig['braceDepth'] === 0 && $token->text === '=') {
                    $sig['inDefaultValue'] = true;
                } elseif ($sig['parenDepth'] === 1 && $sig['bracketDepth'] === 0 && $sig['braceDepth'] === 0 && $token->text === ',') {
                    $sig['inDefaultValue'] = false;
                } elseif ($sig['seenParams'] && $sig['parenDepth'] === 0 && $token->is(T_USE)) {
                    $sig['inUseClause'] = true;
                } elseif ($sig['seenParams'] && $sig['parenDepth'] === 0 && $token->text === ':') {
                    $sig['inReturnType'] = true;
                } elseif ($sig['seenParams'] && $sig['parenDepth'] === 0 && $sig['kind'] === 'function' && $token->text === '{') {
                    unset($sig);
                    array_pop($sigStack);
                } elseif ($sig['seenParams'] && $sig['parenDepth'] === 0 && $sig['kind'] === 'fn' && $token->is(T_DOUBLE_ARROW)) {
                    unset($sig);
                    array_pop($sigStack);
                } elseif ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $sig['braceDepth']++;
                } elseif ($token->text === '}' && $sig['braceDepth'] > 0) {
                    $sig['braceDepth']--;
                }
                unset($sig);
            }

            $activeSig = $sigStack !== [] ? $sigStack[array_key_last($sigStack)] : null;
            $inSignature = $activeSig !== null;
            $inDefaultValue = $activeSig !== null && $activeSig['inDefaultValue'];
            $inReturnType = $activeSig !== null && $activeSig['inReturnType'];

            if ($token->is(T_ATTRIBUTE)) {
                $attrStack[] = ['bracketDepth' => 1, 'parenDepth' => 0];
            } elseif ($attrStack !== []) {
                $attrTopIdx = array_key_last($attrStack);
                if ($token->text === '[') {
                    $attrStack[$attrTopIdx]['bracketDepth']++;
                } elseif ($token->text === ']') {
                    $attrStack[$attrTopIdx]['bracketDepth']--;
                    if ($attrStack[$attrTopIdx]['bracketDepth'] <= 0) {
                        array_pop($attrStack);
                    }
                } elseif ($token->text === '(') {
                    $attrStack[$attrTopIdx]['parenDepth']++;
                } elseif ($token->text === ')' && $attrStack[$attrTopIdx]['parenDepth'] > 0) {
                    $attrStack[$attrTopIdx]['parenDepth']--;
                }
            }

            $activeAttr = $attrStack !== [] ? $attrStack[array_key_last($attrStack)] : null;
            $isAttributeNamePosition = $activeAttr !== null
                && $activeAttr['bracketDepth'] === 1
                && $activeAttr['parenDepth'] === 0
                && ($prevToken?->is(T_ATTRIBUTE) === true || $prevToken?->text === ',');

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

            $isClassTypePosition = (
                (
                    $activeSig !== null
                    && $activeSig['parenDepth'] >= 1
                    && $activeSig['bracketDepth'] === 0
                    && !$activeSig['inDefaultValue']
                    && !$activeSig['inUseClause']
                )
                || $inReturnType
                || ($inCatch && $catchParenDepth === 1)
            );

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

            if ($token->is(T_VARIABLE) && $activeSig === null && !$isMemberAccess) {
                if ($nextToken?->text === '=') {
                    unset($typedParamClasses[$token->text]);
                } else {
                    $this->validateInstanceAccess($token->text, $typedParamClasses, $tokens, $prevToken, $nextIdx, $fileName, $startLine);
                }
            }

            if ($token->is(T_NAME_RELATIVE)) {
                $relative = substr($token->text, 10);
                $prefix = $context['namespace'] !== '' ? '\\' . $context['namespace'] . '\\' : '\\';
                $resolved = $prefix . $relative;
                $this->validateClassAccess($resolved, $tokens, $prevToken, $nextIdx, $fileName, $startLine);
                $result .= $resolved;
                continue;
            }

            if ($token->is(T_NAME_FULLY_QUALIFIED)) {
                $this->validateClassAccess($token->text, $tokens, $prevToken, $nextIdx, $fileName, $startLine);
                $result .= $token->text;
                continue;
            }

            if ($token->is([T_STRING, T_NAME_QUALIFIED])) {
                $lower = strtolower($token->text);

                // Skip member access and declarations
                if ($isMemberAccess) {
                    $result .= $token->text;
                    continue;
                }

                // Skip named argument identifiers (foo(bar: 1)) and goto labels (label:)
                $isNamedArgOrLabel = $nextToken?->text === ':'
                    && ($prevToken === null || in_array($prevToken->text, ['(', ',', ';', '{', '}', ':'], true));
                if ($isNamedArgOrLabel) {
                    $result .= $token->text;
                    continue;
                }

                // Class reference contexts: type hint, catch, attribute, new, instanceof, extends, implements, or Foo::...
                $isClassContext = (
                    $prevToken?->is([T_NEW, T_INSTANCEOF, T_ATTRIBUTE, T_EXTENDS, T_IMPLEMENTS]) === true
                    || $nextToken?->is(T_DOUBLE_COLON) === true
                    || $isClassTypePosition
                    || $isAttributeNamePosition
                );

                if ($isClassContext && !isset(self::BUILTIN_TYPES[$lower]) && !isset(self::RELATIVE_CLASS_KEYWORDS[$lower])) {
                    $resolved = $this->resolveClassName($token->text, $context);
                    $this->validateClassAccess($resolved, $tokens, $prevToken, $nextIdx, $fileName, $startLine);
                    $result .= $resolved;
                    continue;
                }

                // Standalone function call: foo(...) or Sub\foo(...)
                if ($nextToken?->text === '(' && (!$inSignature || $inDefaultValue)) {
                    $result .= $this->resolveFunctionName($token->text, $context);
                    continue;
                }

                // Constant reference (imported, current-namespace, or qualified)
                if (($activeSig === null || $activeSig['inDefaultValue'] || $activeSig['bracketDepth'] > 0) && !isset(self::LITERAL_CONSTANTS[$lower])) {
                    $result .= $this->resolveConstantName($token->text, $context);
                    continue;
                }
            }

            $result .= $token->text;
        }

        return $result;
    }

    /**
     * @return array<string, ReflectionClass<object>>
     */
    private function extractTypedParamClasses(ReflectionFunction $ref): array
    {
        $map = [];
        foreach ($ref->getParameters() as $param) {
            $type = $param->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $className = ltrim($type->getName(), '\\');
            if (class_exists($className) || interface_exists($className)) {
                $map['$' . $param->getName()] = new ReflectionClass($className);
            }
        }

        return $map;
    }

    /**
     * Validate that static member access or `new` instantiation on $resolvedClassName is accessible from global scope.
     *
     * @param list<PhpToken> $tokens
     * @throws RuntimeException
     */
    private function validateClassAccess(
        string $resolvedClassName,
        array $tokens,
        ?PhpToken $prevToken,
        ?int $nextIdx,
        string $fileName,
        int $startLine,
    ): void {
        $fqcn = ltrim($resolvedClassName, '\\');
        if (!class_exists($fqcn) && !interface_exists($fqcn)) {
            return;
        }

        $refClass = new ReflectionClass($fqcn);

        if ($prevToken?->is(T_NEW) === true) {
            $ctor = $refClass->getConstructor();
            if ($ctor !== null && !$ctor->isPublic()) {
                throw new RuntimeException(
                    "Class {$fqcn} has a non-public constructor and cannot be instantiated inside AOT-compiled closures in {$fileName}:{$startLine}"
                );
            }
            return;
        }

        if ($nextIdx === null || !$tokens[$nextIdx]->is(T_DOUBLE_COLON)) {
            return;
        }

        $memberIdx = $this->findNextSignificantIndex($tokens, $nextIdx + 1);
        if ($memberIdx === null) {
            return;
        }

        $memberToken = $tokens[$memberIdx];

        if ($memberToken->is(T_VARIABLE)) {
            $propName = ltrim($memberToken->text, '$');
            if ($refClass->hasProperty($propName) && !$refClass->getProperty($propName)->isPublic()) {
                throw new RuntimeException(
                    "Non-public static property {$fqcn}::\${$propName} cannot be accessed inside AOT-compiled closures in {$fileName}:{$startLine}"
                );
            }
            return;
        }

        if (!$memberToken->is(T_STRING)) {
            return;
        }

        $memberName = $memberToken->text;
        $afterMemberIdx = $this->findNextSignificantIndex($tokens, $memberIdx + 1);
        $afterMemberToken = $afterMemberIdx !== null ? $tokens[$afterMemberIdx] : null;

        if ($afterMemberToken?->text === '(') {
            if ($refClass->hasMethod($memberName) && !$refClass->getMethod($memberName)->isPublic()) {
                throw new RuntimeException(
                    "Non-public method {$fqcn}::{$memberName}() cannot be called inside AOT-compiled closures in {$fileName}:{$startLine}"
                );
            }
            return;
        }

        if (strtolower($memberName) === 'class') {
            return;
        }

        $const = $refClass->getReflectionConstant($memberName);
        if ($const !== false && !$const->isPublic()) {
            throw new RuntimeException(
                "Non-public constant {$fqcn}::{$memberName} cannot be accessed inside AOT-compiled closures in {$fileName}:{$startLine}"
            );
        }
    }

    /**
     * Validate that instance member access on a typed closure parameter is accessible from global scope.
     *
     * @param array<string, ReflectionClass<object>> $typedParamClasses
     * @param list<PhpToken> $tokens
     * @throws RuntimeException
     */
    private function validateInstanceAccess(
        string $varName,
        array $typedParamClasses,
        array $tokens,
        ?PhpToken $prevToken,
        ?int $nextIdx,
        string $fileName,
        int $startLine,
    ): void {
        if (!isset($typedParamClasses[$varName]) || $nextIdx === null) {
            return;
        }

        if (!$tokens[$nextIdx]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            return;
        }

        $memberIdx = $this->findNextSignificantIndex($tokens, $nextIdx + 1);
        if ($memberIdx === null || !$tokens[$memberIdx]->is(T_STRING)) {
            return;
        }

        $refClass = $typedParamClasses[$varName];
        $memberName = $tokens[$memberIdx]->text;
        $afterMemberIdx = $this->findNextSignificantIndex($tokens, $memberIdx + 1);
        $afterMemberToken = $afterMemberIdx !== null ? $tokens[$afterMemberIdx] : null;

        if ($afterMemberToken?->text === '(') {
            if ($refClass->hasMethod($memberName) && !$refClass->getMethod($memberName)->isPublic()) {
                throw new RuntimeException(
                    "Non-public method {$refClass->getName()}::{$memberName}() cannot be called inside AOT-compiled closures in {$fileName}:{$startLine}"
                );
            }
            return;
        }

        if ($refClass->hasProperty($memberName)) {
            $refProp = $refClass->getProperty($memberName);
            if (!$refProp->isPublic()) {
                throw new RuntimeException(
                    "Non-public property {$refClass->getName()}::\${$memberName} cannot be accessed inside AOT-compiled closures in {$fileName}:{$startLine}"
                );
            }

            $isMutation = $prevToken?->is([T_INC, T_DEC]) === true
                || $afterMemberToken?->text === '='
                || $afterMemberToken?->is([
                    T_INC,
                    T_DEC,
                    T_PLUS_EQUAL,
                    T_MINUS_EQUAL,
                    T_MUL_EQUAL,
                    T_DIV_EQUAL,
                    T_CONCAT_EQUAL,
                    T_MOD_EQUAL,
                    T_POW_EQUAL,
                    T_AND_EQUAL,
                    T_OR_EQUAL,
                    T_XOR_EQUAL,
                    T_SL_EQUAL,
                    T_SR_EQUAL,
                    T_COALESCE_EQUAL,
                ]) === true;

            if ($isMutation && ($refProp->isPrivateSet() || $refProp->isProtectedSet())) {
                throw new RuntimeException(
                    "Property {$refClass->getName()}::\${$memberName} has non-public set visibility and cannot be mutated inside AOT-compiled closures in {$fileName}:{$startLine}"
                );
            }
        }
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

    /**
     * @param FileImportContext $context
     */
    private function resolveConstantName(string $name, array $context): string
    {
        if (str_contains($name, '\\')) {
            return $this->resolveClassName($name, $context);
        }

        if (isset($context['consts'][$name])) {
            return '\\' . $context['consts'][$name];
        }

        if ($context['namespace'] !== '' && defined($context['namespace'] . '\\' . $name)) {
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
     * @param array<int, PhpToken> $tokens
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
     * @param array<int, PhpToken> $tokens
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

<?php
declare(strict_types=1);

namespace Jentry\Hydrator\Compiler;

use Closure;
use ReflectionFunction;
use RuntimeException;

final class ClosureCodeExtractor
{
    public function extract(Closure $closure): string
    {
        $ref = new ReflectionFunction($closure);
        $fileName = $ref->getFileName();
        $startLine = $ref->getStartLine();
        $endLine = $ref->getEndLine();

        if ($fileName === false || $startLine === false || $endLine === false) {
            throw new RuntimeException('Cannot extract closure from internal or evaled code.');
        }

        $lines = file($fileName);
        if ($lines === false) {
            throw new RuntimeException("Cannot read file {$fileName}");
        }


        $chunk = implode('', array_slice($lines, $startLine - 1, $endLine - $startLine + 1));
        if (!preg_match('/(static\s+)function\s*\(/', $chunk, $matches, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException(
                "Only static functions (static function () { ... }) are supported for AOT compilation in {$fileName}:{$startLine}"
            );
        }

        $functionCode = $this->extractWithTokenizer($chunk);
        return '(' . trim((string)$functionCode) . ')';
    }

    private function extractWithTokenizer(string $snippet): ?string
    {
        $tokens = \PhpToken::tokenize('<?php ' . $snippet);

        $capturing = false;
        $braceDepth = 0;
        $result = '';

        foreach ($tokens as $token) {
            if (!$capturing && $token->is(T_STRING) && in_array($token->text, ['pipeline', 'normalize'])) {
                $capturing = true;
                continue;
            }

            if ($capturing) {
                if ($result === '' && ($token->text === ':' || $token->is(T_WHITESPACE))) {
                    continue;
                }

                $result .= $token->text;

                if ($token->text === '{') {
                    $braceDepth++;
                } elseif ($token->text === '}') {
                    $braceDepth--;
                    if ($braceDepth === 0) {

                        return $result;
                    }
                }
            }
        }

        return null;
    }
}

<?php

namespace Tests\Support;

use PhpToken;

/** Finds the catch-all blocks (Exception / Throwable) of a PHP file and says whether each one records the error. */
class CatchBlocks
{
    /** @return list<array{line: int, open: int, variable: ?string, close_paren: int, records: bool, body: string}> byte offsets */
    public static function generic(string $source): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($source), fn ($t) => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
        $found = [];
        foreach ($tokens as $i => $token) {
            if (! $token->is(T_CATCH)) {
                continue;
            }
            $types = [];
            $variable = null;
            for ($j = $i + 2; $tokens[$j]->text !== ')'; $j++) {
                if ($tokens[$j]->is(T_VARIABLE)) {
                    $variable = $tokens[$j]->text;
                } elseif ($tokens[$j]->text !== '|') {
                    $types[] = ltrim($tokens[$j]->text, '\\');
                }
            }
            if (! array_intersect($types, ['Exception', 'Throwable'])) {
                continue;
            }
            $closeParen = $tokens[$j]->pos;
            $open = $j + 1;
            $depth = 0;
            $records = false;
            for ($k = $open; $k < count($tokens); $k++) {
                $t = $tokens[$k];
                if ($t->text === '{' || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                } elseif ($t->text === '}') {
                    if (--$depth === 0) {
                        break;
                    }
                }
                $next = $tokens[$k + 1]->text ?? '';
                $previous = $tokens[$k - 1]->text ?? '';
                $records = $records || $t->is(T_THROW)
                    || (in_array(ltrim($t->text, '\\'), ['report', 'logger'], true) && $next === '(' && ! in_array($previous, ['->', '::', 'function'], true))
                    || (preg_match('/(^|\\\\)Log$/', $t->text) && $next === '::');
            }
            $found[] = [
                'line' => $token->line, 'open' => $tokens[$open]->pos, 'variable' => $variable, 'close_paren' => $closeParen,
                'records' => $records, 'body' => substr($source, $tokens[$open]->pos, $tokens[$k]->pos - $tokens[$open]->pos + 1),
            ];
        }

        return $found;
    }

    /** @return list<string> the controller files that are in use */
    public static function controllerFiles(string $root): array
    {
        $files = array_merge(
            glob($root . '/Modules/*/Http/Controllers/*.php'),
            glob($root . '/app/Http/Controllers/*.php'),
            glob($root . '/app/Http/Controllers/*/*.php'),
        );

        // ProductionController_temp.php is a leftover copy that no route uses.
        return array_values(array_filter($files, fn ($file) => ! str_ends_with($file, '_temp.php')));
    }
}

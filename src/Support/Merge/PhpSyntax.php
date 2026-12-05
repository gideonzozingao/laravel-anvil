<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Merge;

/**
 * A textually clean merge is not a semantically clean one.
 *
 * Where a file repeats the same line many times (`}`, a blank line) the line
 * alignment is ambiguous, and two edits can merge without a conflict yet drop or
 * double a brace. Run the merged result of every `.php` file through this before
 * writing it, and treat a failure as a conflict.
 *
 * In-process, no subprocess: TOKEN_PARSE makes the tokenizer run the real
 * parser. It judges against the PHP running Anvil, which is the PHP the
 * generated code has to load under.
 */
final class PhpSyntax
{
    public static function isValid(string $code): bool
    {
        try {
            token_get_all($code, TOKEN_PARSE);

            return true;
        } catch (\ParseError) {
            return false;
        }
    }
}

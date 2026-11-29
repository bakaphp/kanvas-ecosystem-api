<?php

declare(strict_types=1);

namespace Kanvas\CodeStyle;

use PhpCsFixer\AbstractFixer;
use PhpCsFixer\FixerDefinition\CodeSample;
use PhpCsFixer\FixerDefinition\FixerDefinition;
use PhpCsFixer\FixerDefinition\FixerDefinitionInterface;
use PhpCsFixer\Tokenizer\Tokens;
use SplFileInfo;

/**
 * The house rule php-cs-fixer has no built-in for: a named function or method signature goes one
 * parameter per line when it has four or more parameters, or when it does not fit on one line.
 *
 * It only breaks the line after the opening parenthesis. `method_argument_space` with
 * `ensure_fully_multiline`, already in the shared config, then spreads the rest and `braces_position`
 * pulls the brace up, so this stays in step with whatever those two are configured to do.
 *
 * Closures and arrow functions are left alone: one passed as an argument reads better on one line.
 */
final class VerticalSignatureFixer extends AbstractFixer
{
    public const int MAX_INLINE_PARAMETERS = 3;

    public const int MAX_LINE_LENGTH = 120;

    public function getName(): string
    {
        return 'Kanvas/vertical_signature';
    }

    public function getDefinition(): FixerDefinitionInterface
    {
        return new FixerDefinition(
            'A signature with four or more parameters, or one too long for its line, has one parameter per line.',
            [new CodeSample("<?php\nfunction total(int \$a, int \$b, int \$c, int \$d): int\n{\n}\n")]
        );
    }

    /** Before `method_argument_space` (30), which finishes what this starts. */
    public function getPriority(): int
    {
        return 31;
    }

    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isTokenKindFound(T_FUNCTION);
    }

    protected function applyFix(SplFileInfo $file, Tokens $tokens): void
    {
        for ($index = $tokens->count() - 1; $index >= 0; $index--) {
            if (! $tokens[$index]->isGivenKind(T_FUNCTION)) {
                continue;
            }

            $open = $tokens->getNextTokenOfKind($index, ['(']);
            if ($open === null || ! $tokens[$tokens->getPrevMeaningfulToken($open)]->isGivenKind(T_STRING)) {
                continue;
            }

            $close = $tokens->findBlockEnd(Tokens::BLOCK_TYPE_PARENTHESIS_BRACE, $open);
            $parameters = $this->parameterCount($tokens, $open, $close);
            if ($parameters === 0 || $this->spansLines($tokens, $open, $close)) {
                continue;
            }

            $tooLong = $this->lineLength($tokens, $index) > self::MAX_LINE_LENGTH;
            if ($parameters > self::MAX_INLINE_PARAMETERS || $tooLong) {
                $tokens->ensureWhitespaceAtIndex($open + 1, 0, "\n");
            }
        }
    }

    private function parameterCount(Tokens $tokens, int $open, int $close): int
    {
        if ($tokens->getNextMeaningfulToken($open) === $close) {
            return 0;
        }

        $depth = 0;
        $count = 1;
        for ($index = $open + 1; $index < $close; $index++) {
            $content = $tokens[$index]->getContent();

            if (in_array($content, ['(', '[', '{', '#['], true)) {
                $depth++;
            } elseif (in_array($content, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($content === ',' && $depth === 0 && $tokens->getNextMeaningfulToken($index) !== $close) {
                $count++;
            }
        }

        return $count;
    }

    private function spansLines(Tokens $tokens, int $open, int $close): bool
    {
        for ($index = $open + 1; $index < $close; $index++) {
            if (str_contains($tokens[$index]->getContent(), "\n")) {
                return true;
            }
        }

        return false;
    }

    /**
     * The whole line the signature sits on, indentation and return type included.
     */
    private function lineLength(Tokens $tokens, int $index): int
    {
        $length = 0;

        for ($before = $index - 1; $before >= 0; $before--) {
            $content = $tokens[$before]->getContent();
            $newline = strrpos($content, "\n");
            if ($newline !== false) {
                $length += mb_strlen(substr($content, $newline + 1));

                break;
            }
            $length += mb_strlen($content);
        }

        for ($after = $index, $last = $tokens->count(); $after < $last; $after++) {
            $content = $tokens[$after]->getContent();
            $newline = strpos($content, "\n");
            if ($newline !== false) {
                return $length + mb_strlen(substr($content, 0, $newline));
            }
            $length += mb_strlen($content);
        }

        return $length;
    }
}

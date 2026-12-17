<?php

declare(strict_types=1);

namespace Maatify\Settings\Tooling;

use PhpToken;

/**
 * Verifies the PER Coding Style 3.1 rules that php-cs-fixer's newest rule set
 * (`@PER-CS3x0`, PER Coding Style 3.0) does not enforce.
 *
 * It complements the fixer: the fixer proves the 3.0 baseline, this verifier proves
 * the deltas introduced by 3.1 (spec sections 4.7, 5.2, 6.2, 6.4, 7, 8, 9 and 11).
 * It is a read-only, deterministic token check.
 *
 * Findings have a severity that follows the RFC 2119 keyword of the PER rule: a MUST / MUST NOT
 * rule produces a violation (returned by {@see self::verify()}, fails `composer format:check`); a
 * SHOULD rule produces an advisory (returned by {@see self::advise()}, printed but never failing).
 */
final class PerCs31Verifier
{
    /** @var list<string> */
    private const TERMINATORS = ['break', 'continue', 'return', 'throw', 'goto', 'exit', 'die'];

    /** A clear comment marking a deliberate lack of `break` (3.1 section 5.2), for example "No break". */
    private const FALL_THROUGH_COMMENT = '/\b(?:no[\s-]*break|fall[\s-]*s?[\s-]*through|falls?\s+through|deliberate|intentional(?:ly)?)\b/i';

    private readonly ?int $pipeTokenId;

    /**
     * @param int|null $pipeTokenId id of the single `|>` token; null resolves it from the running PHP:
     *                              `T_PIPE` on PHP 8.5 and later, none on PHP 8.4 where `|>` is tokenized
     *                              as `|` followed by `>`. Tests pass an id to simulate the 8.5 tokenizer.
     */
    public function __construct(?int $pipeTokenId = null)
    {
        $this->pipeTokenId = $pipeTokenId ?? self::runtimePipeTokenId();
    }

    private static function runtimePipeTokenId(): ?int
    {
        return defined('T_PIPE') ? self::asInt(constant('T_PIPE')) : null;
    }

    private static function asInt(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /**
     * @return list<string> one `line: message` entry per violation of a MUST rule
     */
    public function verify(string $code): array
    {
        return $this->verifyTokens(PhpToken::tokenize($code));
    }

    /**
     * @return list<string> one `line: message` entry per departure from a SHOULD recommendation
     */
    public function advise(string $code): array
    {
        return $this->adviseTokens(PhpToken::tokenize($code));
    }

    /**
     * Verifies an already tokenized file; lets tests exercise the token shapes of other PHP versions.
     *
     * @param array<PhpToken> $tokens
     * @return list<string> one `line: message` entry per violation of a MUST rule
     */
    public function verifyTokens(array $tokens): array
    {
        return $this->analyse($tokens)['violations'];
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string> one `line: message` entry per departure from a SHOULD recommendation
     */
    public function adviseTokens(array $tokens): array
    {
        return $this->analyse($tokens)['advisories'];
    }

    /**
     * @param array<PhpToken> $tokens
     * @return array{violations: list<string>, advisories: list<string>}
     */
    private function analyse(array $tokens): array
    {
        $violations = [];
        $advisories = [];

        foreach ($tokens as $index => $token) {
            $line = $token->line;

            // 4.7 says clone() SHOULD always be called with parentheses: an advisory, not a violation.
            if ($token->id === T_CLONE && ($this->nextSignificant($tokens, $index)?->text !== '(')) {
                $advisories[] = $line . ': 4.7 clone should be called with parentheses (SHOULD)';
            }

            // PHP 8.5 tokenizes `|>` as one token; PHP 8.4 as `|` followed by `>`.
            $singleToken = $this->pipeTokenId !== null && $token->id === $this->pipeTokenId;
            $splitTokens = $token->text === '|' && ($tokens[$index + 1]->text ?? '') === '>';
            if ($singleToken || $splitTokens) {
                $after = $tokens[$index + ($singleToken ? 1 : 2)] ?? null;
                if (!$this->isWhitespace($tokens[$index - 1] ?? null) || !$this->isWhitespace($after)) {
                    $violations[] = $line . ': 6.2 the pipe operator must be preceded and followed by a space';
                }
                $violations = [...$violations, ...$this->pipePlacement($tokens, $index, $index + ($singleToken ? 1 : 2))];
            }

            if ($token->id === T_FUNCTION) {
                $violations = [...$violations, ...$this->emptyClosure($tokens, $index)];
            }

            if ($token->id === T_NEW) {
                $violations = [...$violations, ...$this->anonymousClassAttributes($tokens, $index)];
            }

            if ($token->text === '[') {
                $violations = [...$violations, ...$this->arrayBracket($tokens, $index)];
            }

            if ($token->id === T_SWITCH) {
                $violations = [...$violations, ...$this->switchBody($tokens, $index)];
            }

            if ($token->id === T_ENUM && $this->isEnumDeclaration($tokens, $index)) {
                $violations = [...$violations, ...$this->enumMembers($tokens, $index)];
            }
        }

        return ['violations' => $violations, 'advisories' => $advisories];
    }

    /**
     * 6.4: a split pipe chain keeps `|>` at the beginning of each continuation line, and every
     * continuation line is indented relative to the first line of the statement.
     *
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function pipePlacement(array $tokens, int $pipe, int $afterIndex): array
    {
        $line = $tokens[$pipe]->line;
        // Whitespace and comments after the operator count: a comment between `|>` and the line
        // break does not make the operator the first token of the continuation line.
        for ($i = $afterIndex; $i < count($tokens) && $tokens[$i]->isIgnorable(); ++$i) {
            if (str_contains($tokens[$i]->text, "\n")) {
                return [$line . ': 6.4 the pipe operator must begin the continuation line, not end a line'];
            }
        }

        $before = $tokens[$pipe - 1] ?? null;
        if ($before === null || !$this->isWhitespace($before) || !str_contains($before->text, "\n")) {
            return [];
        }
        $continuationIndent = strlen(substr($before->text, (int) strrpos($before->text, "\n") + 1));
        if ($continuationIndent <= $this->statementIndent($tokens, $pipe)) {
            return [$line . ': 6.4 the continuation lines of a pipe chain must be indented'];
        }

        return [];
    }

    /**
     * Indentation (in characters) of the first line of the statement that contains the token.
     *
     * @param array<PhpToken> $tokens
     */
    private function statementIndent(array $tokens, int $index): int
    {
        $start = 0;
        for ($i = $index - 1; $i >= 0; --$i) {
            if ($tokens[$i]->text === ';' || $tokens[$i]->text === '{' || $tokens[$i]->text === '}' || $tokens[$i]->id === T_OPEN_TAG) {
                $start = $i + 1;
                break;
            }
        }
        while ($start < $index && $tokens[$start]->isIgnorable()) {
            ++$start;
        }
        for ($j = $start - 1; $j >= 0; --$j) {
            $position = strrpos($tokens[$j]->text, "\n");
            if ($position !== false) {
                return strlen(substr($tokens[$j]->text, $position + 1));
            }
        }

        return 0;
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function emptyClosure(array $tokens, int $function): array
    {
        $next = $this->nextSignificant($tokens, $function);
        if ($next === null || ($next->text !== '(' && $next->text !== '&')) {
            return [];
        }

        $open = $this->findBodyOpen($tokens, $function);
        if ($open === null) {
            return [];
        }
        $close = $this->nextSignificantIndex($tokens, $open);
        if ($close === null || $tokens[$close]->text !== '}') {
            return [];
        }
        $between = '';
        for ($i = $open + 1; $i < $close; ++$i) {
            $between .= $tokens[$i]->text;
        }
        if ($between !== '' || !$this->isSingleSpaceBefore($tokens, $open)) {
            return [$tokens[$function]->line . ': 7 an empty closure body must be written as {} on the same line, after a space'];
        }

        return [];
    }

    /**
     * 8: if an anonymous class has attributes, they must start on the line after `new`,
     * indented once (4 spaces), and the remaining anonymous class declaration after the
     * final attribute must start on a new line with the same indentation as the attributes.
     *
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function anonymousClassAttributes(array $tokens, int $new): array
    {
        $first = $this->nextSignificantIndex($tokens, $new);
        if ($first === null || $tokens[$first]->id !== T_ATTRIBUTE) {
            return [];
        }

        $violations = [];
        $expectedIndent = $this->lineIndent($tokens, $new) + 4;
        $prevEnd = $new;
        $current = $first;

        while ($current !== null && $tokens[$current]->id === T_ATTRIBUTE) {
            if ($tokens[$current]->line <= $tokens[$prevEnd]->line) {
                $message = $prevEnd === $new
                    ? '8 attributes of an anonymous class must start on the line after new'
                    : '8 each attribute of an anonymous class must start on a new line';
                $violations[] = $tokens[$current]->line . ': ' . $message;
            } else {
                if ($tokens[$current]->line !== $tokens[$prevEnd]->line + 1) {
                    $message = $prevEnd === $new
                        ? '8 attributes of an anonymous class must start on the line immediately after new'
                        : '8 attributes of an anonymous class must be placed on consecutive lines';
                    $violations[] = $tokens[$current]->line . ': ' . $message;
                }
                if ($this->lineIndent($tokens, $current) !== $expectedIndent) {
                    $violations[] = $tokens[$current]->line . ': 8 attributes of an anonymous class must be indented one level (4 spaces) from the new line';
                }
            }

            $close = $this->matchingAttributeClose($tokens, $current);
            if ($close === null) {
                return $violations;
            }

            $prevEnd = $close;
            $current = $this->nextSignificantIndex($tokens, $close);
        }

        if ($current !== null && $this->isAnonymousClassStart($tokens, $current)) {
            if ($tokens[$current]->line <= $tokens[$prevEnd]->line) {
                $violations[] = $tokens[$current]->line . ': 8 anonymous class declaration must start on a new line after the final attribute';
            } else {
                if ($tokens[$current]->line !== $tokens[$prevEnd]->line + 1) {
                    $violations[] = $tokens[$current]->line . ': 8 anonymous class declaration must start on the line immediately after the final attribute';
                }
                if ($this->lineIndent($tokens, $current) !== $expectedIndent) {
                    $violations[] = $tokens[$current]->line . ': 8 anonymous class declaration must be aligned with its attributes';
                }
            }
        }

        return $violations;
    }

    /** @param array<PhpToken> $tokens */
    private function isAnonymousClassStart(array $tokens, int $index): bool
    {
        if ($tokens[$index]->id === T_CLASS) {
            return true;
        }

        if ($tokens[$index]->id === T_READONLY) {
            $next = $this->nextSignificant($tokens, $index);

            return $next !== null && $next->id === T_CLASS;
        }

        return false;
    }

    /** @param array<PhpToken> $tokens */
    private function matchingAttributeClose(array $tokens, int $attributeStart): ?int
    {
        $depth = 1;
        $count = count($tokens);
        for ($i = $attributeStart + 1; $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($token->id === T_ATTRIBUTE || $token->text === '[') {
                ++$depth;
            } elseif ($token->text === ']') {
                --$depth;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Leading horizontal whitespace (in characters) of the line containing the token.
     *
     * @param array<PhpToken> $tokens
     */
    private function lineIndent(array $tokens, int $index): int
    {
        $prefix = '';
        for ($i = $index - 1; $i >= 0; --$i) {
            $text = $tokens[$i]->text;
            $newline = strrpos($text, "\n");
            if ($newline !== false) {
                $prefix = substr($text, $newline + 1) . $prefix;
                break;
            }
            $prefix = $text . $prefix;
        }

        return strlen($prefix) - strlen(ltrim($prefix, " \t"));
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function arrayBracket(array $tokens, int $index): array
    {
        $before = $tokens[$index - 1] ?? null;
        $after = $tokens[$index + 1] ?? null;
        if ($before === null || !$this->isWhitespace($before) || !str_contains($before->text, "\n")) {
            return [];
        }
        if ($after === null || !$this->isWhitespace($after) || !str_contains($after->text, "\n")) {
            return [];
        }
        $previous = $this->previousSignificant($tokens, $index);
        // An index access (`$a\n['k']`) is not an array literal.
        if ($previous === null || $previous->id === T_VARIABLE || $previous->text === ']' || $previous->text === ')') {
            return [];
        }

        return [$tokens[$index]->line . ': 11 the opening bracket of a multiline array must not be on its own line'];
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function switchBody(array $tokens, int $switch): array
    {
        $violations = [];
        $open = $this->findBlockOpen($tokens, $switch);
        if ($open === null) {
            return [];
        }
        $close = $this->matchingBrace($tokens, $open);
        $groupStart = null;
        $depth = 0;
        for ($i = $open + 1; $i < $close; ++$i) {
            $token = $tokens[$i];
            if ($token->text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                ++$depth;
            } elseif ($token->text === '}') {
                --$depth;
            }
            if ($depth !== 0 || ($token->id !== T_CASE && $token->id !== T_DEFAULT)) {
                continue;
            }
            if ($groupStart !== null) {
                $violations = [...$violations, ...$this->caseGroup($tokens, $groupStart, $i, false)];
            }
            $groupStart = $i;
        }
        if ($groupStart !== null) {
            $violations = [...$violations, ...$this->caseGroup($tokens, $groupStart, $close, true)];
        }

        return $violations;
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function caseGroup(array $tokens, int $start, int $end, bool $isLastGroup): array
    {
        $label = null;
        $paren = 0;
        for ($i = $start + 1; $i < $end; ++$i) {
            if ($tokens[$i]->text === '(') {
                ++$paren;
            } elseif ($tokens[$i]->text === ')') {
                --$paren;
            } elseif ($paren === 0 && ($tokens[$i]->text === ':' || $tokens[$i]->text === ';')) {
                $label = $i;
                break;
            }
        }
        if ($label === null) {
            return [];
        }

        $violations = [];
        $first = $this->nextSignificantIndex($tokens, $label);
        if ($first !== null && $first < $end && $tokens[$first]->text === '{') {
            $violations[] = $tokens[$start]->line . ': 5.2 a case body must not be wrapped in {}';
        }

        $statements = [];
        $statementEnds = [];
        $statementStart = null;
        $depth = 0;
        for ($i = $label + 1; $i < $end; ++$i) {
            $token = $tokens[$i];
            if ($token->isIgnorable()) {
                continue;
            }
            $statementStart ??= $i;
            if ($token->text === '{' || $token->text === '(' || $token->text === '[') {
                ++$depth;
            } elseif ($token->text === '}' || $token->text === ')' || $token->text === ']') {
                --$depth;
            }
            if ($depth === 0 && ($token->text === ';' || $token->text === '}')) {
                $statements[] = $statementStart;
                $statementEnds[] = $i;
                $statementStart = null;
            }
        }
        $lastStatement = count($statements) - 1;
        if ($lastStatement >= 0 && !in_array(strtolower($tokens[$statements[$lastStatement]]->text), self::TERMINATORS, true)) {
            $documentedFallThrough = !$isLastGroup && $this->hasFallThroughComment($tokens, $statementEnds[$lastStatement], $end);
            if (!$documentedFallThrough) {
                $violations[] = $tokens[$start]->line . ': 5.2 every non-empty case must end with a terminating statement, or with a clear comment when it deliberately falls through to the next case';
            }
        }

        $condition = '';
        for ($i = $start + 1; $i < $label; ++$i) {
            $condition .= $tokens[$i]->text;
        }
        if (str_contains($condition, "\n") && !$this->wrappedMultilineCase($tokens, $start, $label)) {
            $violations[] = $tokens[$start]->line . ': 5.2 a multi-line case condition must be wrapped in parentheses closed on their own line';
        }

        return $violations;
    }

    /**
     * A non-empty case may continue into the next one only with a clear comment after its last
     * statement (3.1 section 5.2); the final case of a switch has nothing to fall into.
     *
     * @param array<PhpToken> $tokens
     */
    private function hasFallThroughComment(array $tokens, int $afterIndex, int $end): bool
    {
        for ($i = $afterIndex + 1; $i < $end; ++$i) {
            if (($tokens[$i]->id === T_COMMENT || $tokens[$i]->id === T_DOC_COMMENT) && preg_match(self::FALL_THROUGH_COMMENT, $tokens[$i]->text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param array<PhpToken> $tokens */
    private function wrappedMultilineCase(array $tokens, int $start, int $label): bool
    {
        $first = $this->nextSignificant($tokens, $start);
        $last = $this->previousSignificant($tokens, $label);
        if ($first === null || $last === null || $first->text !== '(' || $last->text !== ')') {
            return false;
        }
        $beforeClose = $tokens[$label - 1] ?? null;
        $lastIndex = $this->previousSignificantIndex($tokens, $label);

        return $lastIndex !== null && $beforeClose !== null && str_contains($tokens[$lastIndex - 1]->text, "\n");
    }

    /** @param array<PhpToken> $tokens */
    private function isEnumDeclaration(array $tokens, int $index): bool
    {
        $next = $this->nextSignificant($tokens, $index);
        $before = $this->previousSignificant($tokens, $index);

        return $next !== null && $next->id === T_STRING && ($before === null || $before->id !== T_DOUBLE_COLON);
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function enumMembers(array $tokens, int $enum): array
    {
        $open = $this->findBlockOpen($tokens, $enum);
        if ($open === null) {
            return [];
        }
        $close = $this->matchingBrace($tokens, $open);
        $violations = [];
        $depth = 0;
        for ($i = $open + 1; $i < $close; ++$i) {
            if ($tokens[$i]->text === '{') {
                ++$depth;
            } elseif ($tokens[$i]->text === '}') {
                --$depth;
            } elseif ($depth === 0 && $tokens[$i]->id === T_PROTECTED) {
                $violations[] = $tokens[$i]->line . ': 9 enum members must be public or private, never protected';
            }
        }

        return $violations;
    }

    /** @param array<PhpToken> $tokens */
    private function findBodyOpen(array $tokens, int $function): ?int
    {
        $depth = 0;
        for ($i = $function + 1; $i < count($tokens); ++$i) {
            $text = $tokens[$i]->text;
            if ($text === '(') {
                ++$depth;
            } elseif ($text === ')') {
                --$depth;
            } elseif ($depth === 0 && $text === '{') {
                return $i;
            } elseif ($depth === 0 && ($text === ';' || $tokens[$i]->id === T_DOUBLE_ARROW)) {
                return null;
            }
        }

        return null;
    }

    /** @param array<PhpToken> $tokens */
    private function findBlockOpen(array $tokens, int $from): ?int
    {
        $depth = 0;
        for ($i = $from + 1; $i < count($tokens); ++$i) {
            $text = $tokens[$i]->text;
            if ($text === '(') {
                ++$depth;
            } elseif ($text === ')') {
                --$depth;
            } elseif ($depth === 0 && $text === '{') {
                return $i;
            }
        }

        return null;
    }

    /** @param array<PhpToken> $tokens */
    private function matchingBrace(array $tokens, int $open): int
    {
        $depth = 0;
        for ($i = $open; $i < count($tokens); ++$i) {
            $token = $tokens[$i];
            if ($token->text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                ++$depth;
            } elseif ($token->text === '}') {
                --$depth;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return count($tokens) - 1;
    }

    /** @param array<PhpToken> $tokens */
    private function isSingleSpaceBefore(array $tokens, int $open): bool
    {
        $before = $tokens[$open - 1] ?? null;

        return $before !== null && $before->text === ' ';
    }

    private function isWhitespace(?PhpToken $token): bool
    {
        return $token !== null && $token->id === T_WHITESPACE;
    }

    /** @param array<PhpToken> $tokens */
    private function nextSignificant(array $tokens, int $index): ?PhpToken
    {
        $next = $this->nextSignificantIndex($tokens, $index);

        return $next === null ? null : $tokens[$next];
    }

    /** @param array<PhpToken> $tokens */
    private function nextSignificantIndex(array $tokens, int $index): ?int
    {
        for ($i = $index + 1; $i < count($tokens); ++$i) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }

    /** @param array<PhpToken> $tokens */
    private function previousSignificant(array $tokens, int $index): ?PhpToken
    {
        $previous = $this->previousSignificantIndex($tokens, $index);

        return $previous === null ? null : $tokens[$previous];
    }

    /** @param array<PhpToken> $tokens */
    private function previousSignificantIndex(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; --$i) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }
}

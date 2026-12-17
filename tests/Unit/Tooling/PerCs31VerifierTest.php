<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Tooling;

use Maatify\Settings\Tooling\PerCs31Verifier;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/lib/PerCs31Verifier.php';

/** Each PER Coding Style 3.1 delta the verifier owns is detected, and compliant code passes. */
final class PerCs31VerifierTest extends TestCase
{
    /** @return array<string, array{string, string}> snippet => expected rule fragment */
    public static function violations(): array
    {
        return [
            '5.2 case body wrapped in braces' => ["<?php\nswitch (\$a) {\n    case 1: {\n        foo();\n        break;\n    }\n}\n", '5.2 a case body must not be wrapped'],
            '5.2 last case without a terminating statement' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        break;\n    default:\n        bar();\n}\n", '5.2 every non-empty case must end'],
            '5.2 multi-line case condition without parentheses' => ["<?php\nswitch (true) {\n    case \$a\n        && \$b:\n        foo();\n        break;\n}\n", '5.2 a multi-line case condition'],
            '5.2 non-final case falls through without a comment' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n    case 2:\n        bar();\n        break;\n}\n", '5.2 every non-empty case must end'],
            '5.2 non-final case with an unrelated comment instead of a fall-through note' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        // TODO refactor\n    case 2:\n        bar();\n        break;\n}\n", '5.2 every non-empty case must end'],
            '5.2 final case cannot use a fall-through comment' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        break;\n    default:\n        bar();\n        // No break\n}\n", '5.2 every non-empty case must end'],
            '6.2 pipe operator without spaces' => ["<?php\n\$r = \$x|>trim(...);\n", '6.2 the pipe operator'],
            '7 empty closure body on several lines' => ["<?php\n\$f = function () {\n};\n", '7 an empty closure'],
            '7 empty closure body without a space' => ["<?php\n\$f = function (){};\n", '7 an empty closure'],
            '8 anonymous class attribute on the new line' => ["<?php\n\$o = new #[Attr]\n    class {\n    };\n", '8 attributes of an anonymous class'],
            '8 anonymous class attribute aligned with new instead of indented' => ["<?php\nfunction anonymous(): object\n{\n    return new\n    #[Marker]\n    class {};\n}\n", '8 attributes of an anonymous class must be indented one level'],
            '8 anonymous class attribute over-indented' => ["<?php\n\$o = new\n        #[Attr]\n        class {\n        };\n", '8 attributes of an anonymous class must be indented one level'],
            '8 second anonymous class attribute on the same line as the first' => ["<?php\n\$o = new\n    #[Attr1] #[Attr2]\n    class {\n    };\n", '8 each attribute of an anonymous class must start on a new line'],
            '8 anonymous class declaration on the same line as the attribute' => ["<?php\n\$o = new\n    #[Attr] class {\n    };\n", '8 anonymous class declaration must start on a new line'],
            '8 anonymous class declaration not aligned with its attributes' => ["<?php\n\$o = new\n    #[Attr]\nclass {\n};\n", '8 anonymous class declaration must be aligned with its attributes'],
            '8 readonly anonymous class declaration not aligned with its attributes' => ["<?php\n\$o = new\n    #[Attr]\nreadonly class {\n};\n", '8 anonymous class declaration must be aligned with its attributes'],
            '8 blank line between new and anonymous class attribute' => ["<?php\n\$o = new\n\n    #[Attr]\n    class {\n    };\n", '8 attributes of an anonymous class must start on the line immediately after new'],
            '8 comment line between new and anonymous class attribute' => ["<?php\n\$o = new\n    // comment\n    #[Attr]\n    class {\n    };\n", '8 attributes of an anonymous class must start on the line immediately after new'],
            '8 blank line between consecutive anonymous class attributes' => ["<?php\n\$o = new\n    #[Attr1]\n\n    #[Attr2]\n    class {\n    };\n", '8 attributes of an anonymous class must be placed on consecutive lines'],
            '8 comment line between consecutive anonymous class attributes' => ["<?php\n\$o = new\n    #[Attr1]\n    // comment\n    #[Attr2]\n    class {\n    };\n", '8 attributes of an anonymous class must be placed on consecutive lines'],
            '8 blank line between final attribute and anonymous class declaration' => ["<?php\n\$o = new\n    #[Attr]\n\n    class {\n    };\n", '8 anonymous class declaration must start on the line immediately after the final attribute'],
            '8 comment line between final attribute and anonymous class declaration' => ["<?php\n\$o = new\n    #[Attr]\n    // comment\n    class {\n    };\n", '8 anonymous class declaration must start on the line immediately after the final attribute'],
            '9 protected enum constant' => ["<?php\nenum Size\n{\n    case Small;\n\n    protected const HUGE = 1;\n}\n", '9 enum members'],
            '9 protected enum method' => ["<?php\nenum Size\n{\n    case Small;\n\n    protected function f(): void\n    {\n    }\n}\n", '9 enum members'],
            '11 multiline array bracket on its own line' => ["<?php\n\$a =\n    [\n        1,\n    ];\n", '11 the opening bracket'],
            '11 multiline array argument bracket on its own line' => ["<?php\nfoo(\n    [\n        1,\n    ],\n);\n", '11 the opening bracket'],
        ];
    }

    #[DataProvider('violations')]
    public function testEveryDeltaViolationIsDetected(string $code, string $expected): void
    {
        $violations = (new PerCs31Verifier())->verify($code);

        self::assertNotSame([], $violations, 'No violation reported.');
        self::assertStringContainsString($expected, implode("\n", $violations));
    }

    /** @return array<string, array{string}> */
    public static function compliant(): array
    {
        return [
            'clone without parentheses is only a SHOULD, not a violation' => ["<?php\n\$b = clone \$a;\n"],
            'clone with parentheses' => ["<?php\n\$b = clone(\$a);\n\$c = clone(\$a, ['k' => 1]);\n"],
            'switch with terminated cases' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        break;\n    case 2:\n    case 3:\n        return 1;\n    default:\n        throw new RuntimeException();\n}\n"],
            'wrapped multi-line case condition' => ["<?php\nswitch (true) {\n    case (\n        \$a === 10\n        && \$b === 20\n    ):\n        foo();\n        break;\n}\n"],
            'documented deliberate fall-through (No break)' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        // No break\n    case 2:\n        bar();\n        break;\n}\n"],
            'documented deliberate fall-through (Deliberate fall-through, block comment)' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        /* Deliberate fall-through */\n    case 2:\n        bar();\n        return 1;\n}\n"],
            'documented fall-through (falls through)' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        // falls through\n    default:\n        bar();\n        break;\n}\n"],
            'pipe operator with spaces' => ["<?php\n\$r = \$x |> trim(...) |> strtoupper(...);\n"],
            'empty closure and arrow function' => ["<?php\n\$f = function () {};\n\$g = fn() => null;\n"],
            'non-empty closure' => ["<?php\n\$f = function () {\n    return 1;\n};\n"],
            'anonymous class attribute on the next line' => ["<?php\n\$o = new\n    #[Attr]\n    class {\n    };\n"],
            'anonymous class with multiple and multiline attributes inside a method' => ["<?php\nfunction anonymous(): object\n{\n    return new\n        #[Marker([\n            'k' => 1,\n        ])]\n        #[Second]\n        class {};\n}\n"],
            'readonly anonymous class with attribute' => ["<?php\n\$o = new\n    #[Attr]\n    readonly class {};\n"],
            'anonymous class without attributes' => ["<?php\n\$o = new class {};\n"],
            'private enum constant and public method' => ["<?php\nenum Size: string\n{\n    case Small = 's';\n\n    private const HUGE = 1;\n\n    public function label(): string\n    {\n        return \$this->value;\n    }\n}\n"],
            'multiline array bracket on the assignment line' => ["<?php\n\$a = [\n    1,\n];\nfoo([\n    1,\n]);\nreturn [\n    1,\n];\n"],
            'index access continued on the next line' => ["<?php\n\$v = \$array\n    ['key'];\n"],
            'enum used as a class constant and name' => ["<?php\n\$x = Foo::enum;\nfunction enum() {}\n"],
        ];
    }

    #[DataProvider('compliant')]
    public function testCompliantCodeIsAccepted(string $code): void
    {
        self::assertSame([], (new PerCs31Verifier())->verify($code));
    }

    /** PHP 8.5 tokenizes `|>` as a single token; simulate that stream on any PHP version. */
    public function testThePipeOperatorIsCheckedWhenItIsASingleToken(): void
    {
        $pipe = 100_000;
        $verifier = new PerCs31Verifier($pipe);

        $spaced = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken($pipe, '|>', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertSame([], $verifier->verifyTokens($spaced));

        $tight = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken($pipe, '|>', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertStringContainsString('6.2 the pipe operator', implode("\n", $verifier->verifyTokens($tight)));

        $spaceOnlyBefore = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken($pipe, '|>', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertNotSame([], $verifier->verifyTokens($spaceOnlyBefore));
    }

    /** The split `|` `>` form of PHP 8.4 stays covered, independent of the running PHP, when a single token id is also known. */
    public function testTheSplitPipeFormIsStillCheckedWhenASingleTokenIdIsKnown(): void
    {
        $verifier = new PerCs31Verifier(100_000);

        $tight = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken(ord('|'), '|', 1),
            new PhpToken(ord('>'), '>', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertStringContainsString('6.2 the pipe operator', implode("\n", $verifier->verifyTokens($tight)));

        $spaced = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken(ord('|'), '|', 1),
            new PhpToken(ord('>'), '>', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertSame([], $verifier->verifyTokens($spaced));
    }

    /** On PHP 8.5 and later the real tokenizer is used, so the single-token path is exercised for real. */
    public function testTheRealTokenizerOfThisPhpVersionIsHandled(): void
    {
        if (!defined('T_PIPE')) {
            // PHP 8.4 tokenizes the operator as `|` and `>`; that split form is covered above.
            $this->expectNotToPerformAssertions();

            return;
        }

        $verifier = new PerCs31Verifier();

        self::assertNotSame([], $verifier->verify("<?php\n\$r = \$x|>trim(...);\n"));
        self::assertSame([], $verifier->verify("<?php\n\$r = \$x |> trim(...);\n"));
        self::assertSame([], $verifier->verify("<?php\n\$r = '<foo>'\n    |> strtoupper(...)\n    |> htmlspecialchars(...);\n"));
    }

    public function testCloneWithoutParenthesesIsAnAdvisoryNotAViolation(): void
    {
        $verifier = new PerCs31Verifier();

        self::assertSame([], $verifier->verify("<?php\n\$b = clone \$a;\n"));
        self::assertStringContainsString('4.7 clone should be called with parentheses (SHOULD)', implode("\n", $verifier->advise("<?php\n\$b = clone \$a;\n")));
        self::assertSame([], $verifier->advise("<?php\n\$b = clone(\$a);\n\$c = clone(\$a, ['k' => 1]);\n"));
    }

    /** @return array<string, array{string, string}> code => expected violation fragment ('' means compliant) */
    public static function pipeChains(): array
    {
        return [
            'chain with the operator leading each indented continuation line' => ["<?php\n\$r = '<foo>'\n    |> strtoupper(...)\n    |> htmlspecialchars(...);\n", ''],
            'single-line chain' => ["<?php\n\$r = \$x |> trim(...) |> strtoupper(...);\n", ''],
            'operator ending a line' => ["<?php\n\$r = \$input |>\n    trim(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'operator followed by a line comment, then the operand on the next line' => ["<?php\n\$r = \$input |> // note\n    trim(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'operator followed by a hash comment, then the operand on the next line' => ["<?php\n\$r = \$input |> # note\n    trim(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'operator followed by a block comment, then the operand on the next line' => ["<?php\n\$r = \$input |> /* note */\n    trim(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'comment before a leading operator is fine' => ["<?php\n\$r = \$input // note\n    |> trim(...);\n", ''],
            'second operator ending a line' => ["<?php\n\$r = '<foo>'\n    |> strtoupper(...) |>\n    htmlspecialchars(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'continuation line not indented' => ["<?php\n\$r = '<foo>'\n|> strtoupper(...);\n", '6.4 the continuation lines of a pipe chain must be indented'],
            'continuation line indented like the statement inside a block' => ["<?php\nfunction f() {\n    \$r = '<foo>'\n    |> strtoupper(...);\n}\n", '6.4 the continuation lines of a pipe chain must be indented'],
            'indented chain inside a block' => ["<?php\nfunction f() {\n    \$r = '<foo>'\n        |> strtoupper(...);\n}\n", ''],
        ];
    }

    /**
     * The 6.2 / 6.4 pipe rules hold for both tokenizations, on whatever PHP runs the suite: the
     * single `T_PIPE` token of PHP 8.5 and the split `|` `>` of PHP 8.4.
     */
    #[DataProvider('pipeChains')]
    public function testPipePlacementIsCheckedForBothTokenShapes(string $code, string $expected): void
    {
        $pipeId = self::pipeTokenId();
        $verifier = new PerCs31Verifier($pipeId);

        foreach ([true, false] as $single) {
            $violations = $verifier->verifyTokens(self::shape(PhpToken::tokenize($code), $pipeId, $single));
            $label = $single ? 'single T_PIPE token' : 'split | and > tokens';

            if ($expected === '') {
                self::assertSame([], $violations, $label);
            } else {
                self::assertStringContainsString($expected, implode("\n", $violations), $label);
            }
        }
    }

    /** The real `T_PIPE` id on PHP 8.5 and later, a simulated id on older PHP. */
    private static function pipeTokenId(): int
    {
        return defined('T_PIPE') ? self::integer(constant('T_PIPE')) : 100_000;
    }

    private static function integer(mixed $value): int
    {
        return is_int($value) ? $value : 100_000;
    }

    /**
     * Rewrites a token stream into the requested shape: `|` `>` merged into one token with the pipe id,
     * or a single pipe token split back into `|` and `>`.
     *
     * @param array<PhpToken> $tokens
     * @return array<PhpToken>
     */
    private static function shape(array $tokens, int $pipeId, bool $single): array
    {
        $result = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($single && $token->text === '|' && ($tokens[$i + 1]->text ?? '') === '>') {
                $result[] = new PhpToken($pipeId, '|>', $token->line, $token->pos);
                ++$i;
            } elseif (!$single && $token->text === '|>') {
                $result[] = new PhpToken(ord('|'), '|', $token->line, $token->pos);
                $result[] = new PhpToken(ord('>'), '>', $token->line, $token->pos + 1);
            } else {
                $result[] = $token;
            }
        }

        return $result;
    }
}

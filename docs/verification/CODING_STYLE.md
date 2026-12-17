# Coding Style Verification

The package follows **PHP-FIG PER Coding Style 3.1** (`std-php-coding-style`, see the
[standards manifest](../php-engineering-standards/STANDARDS_MANIFEST.md)). Verification is
repository-owned, non-mutating and deterministic:

```bash
composer format:check   # PER-CS 3.1 delta verifier + php-cs-fixer dry run
composer format         # applies the php-cs-fixer part (mutating; never run by a gate)
```

## Verification surface

PHP-CS-Fixer does not yet ship a PER Coding Style 3.1 rule set; its newest is `@PER-CS3x0`
(PER Coding Style 3.0). The two verifiers together cover the complete 3.1 baseline:

| Obligation | Verified by |
|---|---|
| Every PER Coding Style 3.0 rule | php-cs-fixer, `@PER-CS3x0` in [`.php-cs-fixer.php`](../../.php-cs-fixer.php), with no rule disabled or overridden (so no inherited coverage is removed) |
| 3.1 §4.7 `clone()` called with parentheses (**SHOULD**) | [`scripts/lib/PerCs31Verifier.php`](../../scripts/lib/PerCs31Verifier.php), as an **advisory** only: printed by `composer format:check`, never failing, because the rule is a recommendation and not a MUST |
| 3.1 §5.2 `case` body not wrapped in `{}`; every non-empty `case` terminated, except a non-final `case` that deliberately falls through and says so with a clear comment ("No break", "Deliberate fall-through", "falls through", ...); multi-line `case` condition wrapped in parentheses | `PerCs31Verifier` |
| 3.1 §6.2 pipe operator `\|>` surrounded by spaces; §6.4 a split chain keeps `\|>` at the beginning of each continuation line, and every continuation line is indented relative to the first line of the statement | `PerCs31Verifier`, for both tokenizations: the single `T_PIPE` token of PHP 8.5 and the `\|` followed by `>` of PHP 8.4 |
| 3.1 §7 empty closure body written `{}` on the same line | `PerCs31Verifier` |
| 3.1 §8 attributes of an anonymous class start on the line after `new`, indented once, and the remaining class declaration starts on a new line aligned with the attributes | `PerCs31Verifier` |
| 3.1 §9 enum members public or private, never protected | `PerCs31Verifier` |
| 3.1 §11 opening bracket of a multiline array not on its own line | `PerCs31Verifier` |

The verifier's own behavior is proven by `tests/Unit/Tooling/PerCs31VerifierTest.php`
(every delta detected, compliant code accepted; the single-token pipe form is exercised with
simulated token streams on every PHP version and with the real tokenizer when the suite runs on
PHP 8.5 or later, which the standalone CI matrix does). It covers every package-owned PHP file
(`src`, `tests`, `scripts`, `examples` and `.php-cs-fixer.php`).

## Known limits

- The §6.4 indentation check compares the continuation line with the first line of the
  statement; it does not model every possible way of writing a statement that contains a pipe
  chain inside another expression.
- Findings carry the RFC 2119 level of the PER rule: MUST rules fail the gate, SHOULD
  recommendations (§4.7 `clone()`) are advisories only.
- When php-cs-fixer adds a PER Coding Style 3.1 rule set, replace `@PER-CS3x0` with it and
  remove the corresponding checks from the verifier.

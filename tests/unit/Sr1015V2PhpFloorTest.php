<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * fx-24 / sr1015-t2-02-09 / sr1015-t4-03-16: the plugin says "Requires PHP: 8.0", but the
 * tests run on PHP 8.2+. This test reads every shipped PHP file as tokens and fails on
 * syntax or functions that PHP 8.0 does not have. It is a token check, not a real PHP 8.0
 * parser: it knows the listed features only. Attributes are fine (8.0 parses them); only a
 * `new` inside an attribute is flagged.
 */
final class Sr1015V2PhpFloorTest extends TestCase
{
    /** Global functions added after PHP 8.0, lower case => version. */
    private const NEWER_FUNCTIONS = [
        'array_is_list' => '8.1', 'enum_exists' => '8.1', 'fsync' => '8.1', 'fdatasync' => '8.1',
        'ini_parse_quantity' => '8.2', 'memory_reset_peak_usage' => '8.2', 'openssl_cipher_key_length' => '8.2',
        'curl_upkeep' => '8.2', 'mysqli_execute_query' => '8.2', 'libxml_get_external_entity_loader' => '8.2',
        'sodium_crypto_stream_xchacha20_xor_ic' => '8.2',
        'json_validate' => '8.3', 'mb_str_pad' => '8.3', 'str_increment' => '8.3', 'str_decrement' => '8.3',
        'stream_context_set_options' => '8.3',
        'array_find' => '8.4', 'array_find_key' => '8.4', 'array_any' => '8.4', 'array_all' => '8.4',
        'mb_trim' => '8.4', 'mb_ltrim' => '8.4', 'mb_rtrim' => '8.4', 'mb_ucfirst' => '8.4', 'mb_lcfirst' => '8.4',
        'bcdivmod' => '8.4', 'bcround' => '8.4', 'bcfloor' => '8.4', 'bcceil' => '8.4', 'fpow' => '8.4',
        'grapheme_str_split' => '8.4', 'request_parse_body' => '8.4',
        'http_get_last_response_headers' => '8.4', 'http_clear_last_response_headers' => '8.4',
        'array_first' => '8.5', 'array_last' => '8.5', 'get_error_handler' => '8.5', 'get_exception_handler' => '8.5',
    ];

    /** Namespaces of classes added after PHP 8.0 (Random\Randomizer 8.2, Dom\HTMLDocument and Pdo\Mysql 8.4). */
    private const NEWER_NAMESPACES = ['random\\', 'dom\\', 'pdo\\'];

    private const SKIP = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML];

    /** @return string[] The PHP files that ship in the plugin zip. */
    private static function shipped_files(): array
    {
        $root  = dirname(__DIR__, 2);
        $files = array_merge([$root . '/nova-gate.php', $root . '/uninstall.php'], glob($root . '/includes/*.php') ?: []);
        sort($files);

        return $files;
    }

    public function testShippedFilesUseNothingNewerThanPhp80(): void
    {
        $files = self::shipped_files();
        self::assertGreaterThanOrEqual(12, count($files), 'nova-gate.php, uninstall.php and includes/*.php');

        $found = [];
        foreach ($files as $file) {
            foreach (self::findings((string) file_get_contents($file)) as $finding) {
                $found[] = basename($file) . ':' . $finding;
            }
        }
        self::assertSame([], $found);
    }

    public static function newerCode(): iterable
    {
        yield 'enum' => ['enum X {}', 'enum'];
        yield 'backed enum' => ['enum Suit: string { case A = "a"; }', 'enum'];
        yield 'readonly property' => ['class A { public readonly int $x; }', 'readonly'];
        yield 'readonly class' => ['readonly class A {}', 'readonly'];
        yield 'never return type' => ['function f(): never { exit; }', 'never type'];
        yield 'first-class callable' => ['$f = strlen(...);', 'first-class callable'];
        yield 'first-class method callable' => ['$f = $o->m(...);', 'first-class callable'];
        yield 'new in a parameter default' => ['function f($x = new A()) {}', 'new in an initializer'];
        yield 'new in a promoted parameter' => ['class A { public function __construct(private B $b = new B()) {} }', 'new in an initializer'];
        yield 'new in a static variable' => ['function f() { static $x = new A(); }', 'new in an initializer'];
        yield 'new in a global constant' => ['const X = new A();', 'new in an initializer'];
        yield 'new in an attribute' => ['#[A(new B())] function f() {}', 'new in an initializer'];
        yield 'pure intersection parameter' => ['function f(A&B $x) {}', 'intersection type'];
        yield 'pure intersection return' => ['function f(): A&B {}', 'intersection type'];
        yield 'intersection property' => ['class C { private A&B $x; }', 'intersection type'];
        yield 'DNF type' => ['function f((A&B)|null $x) {}', 'intersection type'];
        yield 'standalone null' => ['function f(): null { return null; }', 'standalone null/false'];
        yield 'standalone false' => ['function f(): false { return false; }', 'standalone null/false'];
        yield 'nullable false' => ['function f(?false $x) {}', 'standalone null/false'];
        yield 'true type' => ['function f(): int|true { return true; }', 'true type'];
        yield 'true property' => ['class C { public true $x = true; }', 'true type'];
        yield 'typed class constant' => ['class C { const string X = "x"; }', 'typed constant'];
        yield 'typed public constant' => ['class C { public const ?int X = 1; }', 'typed constant'];
        yield 'explicit octal' => ['$x = 0o17;', 'explicit octal'];
        yield 'dynamic class constant fetch' => ['$x = C::{$name};', 'dynamic class constant'];
        yield 'array_is_list' => ['$x = array_is_list($a);', 'array_is_list() (8.1)'];
        yield 'json_validate' => ['if (json_validate($s)) {}', 'json_validate() (8.3)'];
        yield 'fully qualified mb_str_pad' => ['$x = \\mb_str_pad($s, 3);', 'mb_str_pad() (8.3)'];
        yield 'str_increment' => ['$x = str_increment("a");', 'str_increment() (8.3)'];
        yield 'array_find' => ['$x = array_find($a, $f);', 'array_find() (8.4)'];
        yield 'Random\\Randomizer' => ['$r = new \\Random\\Randomizer();', 'Random\\Randomizer (8.2+)'];
        yield 'property hook' => ['class C { public string $x { get => "x"; } }', 'property hook'];
    }

    #[DataProvider('newerCode')]
    public function testFlagsNewerSyntax(string $code, string $expected): void
    {
        $findings = self::findings("<?php\n" . $code . "\n");
        self::assertNotSame([], $findings, $code);
        self::assertStringContainsString($expected, implode(' ', $findings), $code);
    }

    public static function php80Code(): iterable
    {
        yield 'union with false' => ['function f(int|false $x): string|false { return false; }'];
        yield 'nullable and mixed' => ['function f(?string $x, mixed $y): ?static { return null; }'];
        yield 'void and array' => ['function f(array $a, callable $c, iterable $i): void {}'];
        yield 'promoted, by-ref and variadic' => ['class A { public function __construct(private ?B $b = null, array &$x = [], int ...$n) {} }'];
        yield 'spread call' => ['f(...$args); $o->m(...$args); $x = [...$a];'];
        yield 'bitwise and' => ['$x = $a & 1; $y = $a & $b; $z = ($a & 1) | 2;'];
        yield 'match, nullsafe, named args' => ['$x = match ($a) { 1 => $o?->m(), default => f(a: 1) };'];
        yield 'str_contains and friends' => ['$x = str_contains($a, "b") && str_starts_with($a, "b") && str_ends_with($a, "b");'];
        yield 'constants' => ['const A = 1, B = 2; class C { public const X = 1; private const Y = [1]; }'];
        yield 'use function and const' => ['namespace N; use const A\\B; use function C\\d; use E\\F;'];
        yield 'attribute' => ['function f(#[\\SensitiveParameter] string $k) {}'];
        yield 'closures' => ['$f = static function ($x) use ($y): int { return 1; }; $g = static fn(int $x): int => $x;'];
        yield 'new static and instanceof' => ['class A { public static function m() { return new static(); } public function n($x) { return $x instanceof static; } }'];
        yield 'static property and variable' => ['class A { public static ?int $x = null; private static array $y = []; } function f() { static $n = 0; }'];
        yield 'method named like a new function' => ['$o->array_is_list(); C::json_validate(); function mb_str_pad() {}'];
        yield 'octal and hex' => ['$x = 017 + 0x1F + 0b1;'];
        yield 'class constant fetch' => ['$x = C::X; $y = C::class; $z = $o::class;'];
        yield 'ternary and alternative syntax' => ['$x = $a ? $b : null; if ($a): endif;'];
    }

    #[DataProvider('php80Code')]
    public function testAcceptsPhp80Syntax(string $code): void
    {
        self::assertSame([], self::findings("<?php\n" . $code . "\n"), $code);
    }

    /**
     * Every feature newer than PHP 8.0 found in $code, as "line: what".
     *
     * @return string[]
     */
    private static function findings(string $code): array
    {
        $t = array_values(array_filter(
            PhpToken::tokenize($code),
            static fn(PhpToken $token): bool => !$token->is(self::SKIP)
        ));
        $n     = count($t);
        $found = [];
        $flag  = static function (PhpToken $at, string $what) use (&$found): void {
            $found[] = $at->line . ': ' . $what;
        };
        $is = static fn(int $i, int|string|array $kind): bool => $i >= 0 && $i < $n && $t[$i]->is($kind);

        for ($i = 0; $i < $n; $i++) {
            $tok = $t[$i];
            if ($tok->is(T_ENUM)) {
                $flag($tok, 'enum (8.1)');
            }
            if ($tok->is(T_READONLY)) {
                $flag($tok, 'readonly (8.1)');
            }
            foreach (['T_PUBLIC_SET', 'T_PROTECTED_SET', 'T_PRIVATE_SET'] as $name) {
                if (defined($name) && $tok->is(constant($name))) {
                    $flag($tok, 'asymmetric visibility (8.4)');
                }
            }
            if ($tok->is('(') && $is($i + 1, T_ELLIPSIS) && $is($i + 2, ')')) {
                $flag($tok, 'first-class callable (8.1)');
            }
            if ($tok->is(T_LNUMBER) && preg_match('/^0o/i', $tok->text) === 1) {
                $flag($tok, 'explicit octal 0o (8.1)');
            }
            if ($tok->is(T_DOUBLE_COLON) && $is($i + 1, '{')) {
                $flag($tok, 'dynamic class constant fetch (8.3)');
            }

            // A call of a global function newer than 8.0 (not a method, not a declaration).
            if ($tok->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && $is($i + 1, '(')
                && !$is($i - 1, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST])) {
                $name = strtolower(ltrim($tok->text, '\\'));
                if (isset(self::NEWER_FUNCTIONS[$name])) {
                    $flag($tok, $name . '() (' . self::NEWER_FUNCTIONS[$name] . ')');
                }
            }
            if ($tok->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $name = strtolower(ltrim($tok->text, '\\'));
                foreach (self::NEWER_NAMESPACES as $prefix) {
                    if (str_starts_with($name, $prefix)) {
                        $flag($tok, ltrim($tok->text, '\\') . ' (8.2+)');
                    }
                }
            }

            // const X = …: typed (8.3) when a second name comes before "=", new inside (8.1).
            if ($tok->is(T_CONST) && !$is($i - 1, T_USE)) {
                if (!$is($i + 2, '=')) {
                    $flag($tok, 'typed constant (8.3)');
                }
                for ($j = $i + 1; $j < $n && !$t[$j]->is(';'); $j++) {
                    if ($t[$j]->is(T_NEW)) {
                        $flag($t[$j], 'new in an initializer (8.1)');
                    }
                }
            }
            // static $x = new …;
            if ($tok->is(T_STATIC) && $is($i + 1, T_VARIABLE)) {
                for ($j = $i + 1; $j < $n && !$t[$j]->is(';'); $j++) {
                    if ($t[$j]->is(T_NEW)) {
                        $flag($t[$j], 'new in an initializer (8.1)');
                    }
                }
            }
            // #[A(new B)]
            if ($tok->is(T_ATTRIBUTE)) {
                $end = self::closing($t, $i, '[', ']');
                for ($j = $i + 1; $j < $end; $j++) {
                    if ($t[$j]->is(T_NEW)) {
                        $flag($t[$j], 'new in an initializer (8.1)');
                    }
                }
            }

            // Function and closure signatures: parameter types, defaults, return type.
            if ($tok->is([T_FUNCTION, T_FN])) {
                $open = $i + 1;
                while ($open < $n && !$t[$open]->is('(')) {
                    if ($t[$open]->is(['{', ';'])) {
                        continue 2;
                    }
                    $open++;
                }
                $close = self::closing($t, $open, '(', ')');
                foreach (self::parameters($t, $open, $close) as $param) {
                    self::check_type($param['type'], $flag, false);
                    foreach ($param['all'] as $p) {
                        if ($p->is(T_NEW)) {
                            $flag($p, 'new in an initializer (8.1)');
                        }
                    }
                }
                $j = $close + 1;
                if ($is($j, T_USE)) {
                    $j = self::closing($t, $j + 1, '(', ')') + 1;
                }
                if ($is($j, ':')) {
                    $type = [];
                    for ($j++; $j < $n && !$t[$j]->is(['{', ';', T_DOUBLE_ARROW]); $j++) {
                        $type[] = $t[$j];
                    }
                    self::check_type($type, $flag, true);
                }
            }

            // Property declarations: visibility (and static) then a type then $name.
            if ($tok->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR]) && !$is($i - 1, [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR, T_STATIC, T_READONLY])) {
                $type = [];
                for ($j = $i + 1; $j < $n; $j++) {
                    if ($t[$j]->is([T_STATIC, T_READONLY, T_PUBLIC, T_PROTECTED, T_PRIVATE])) {
                        continue;
                    }
                    if ($t[$j]->is([T_FUNCTION, T_CONST, T_FN, '=', ';', ','])) {
                        $type = null;
                        break;
                    }
                    if ($t[$j]->is(T_VARIABLE)) {
                        break;
                    }
                    $type[] = $t[$j];
                }
                if ($type !== null && $j < $n) {
                    self::check_type($type, $flag, false);
                    if ($is($j + 1, '{')) {
                        $flag($t[$j], 'property hook (8.4)');
                    }
                }
            }
        }

        return $found;
    }

    /**
     * The tokens of a type declaration, checked for types PHP 8.0 does not have.
     *
     * @param PhpToken[] $type
     */
    private static function check_type(array $type, callable $flag, bool $return): void
    {
        if ($type === []) {
            return;
        }
        $members = [];
        foreach ($type as $p) {
            if ($p->is(T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG) || $p->is('(')) {
                $flag($p, 'intersection type / DNF type (8.1/8.2)');

                return;
            }
            if (!$p->is(['?', '|', ')'])) {
                $members[] = strtolower($p->text);
            }
        }
        if (in_array('true', $members, true)) {
            $flag($type[0], 'true type (8.2)');
        }
        if (in_array('never', $members, true)) {
            $flag($type[0], 'never type (8.1)');
        }
        if (count($members) === 1 && in_array($members[0], ['null', 'false'], true)) {
            $flag($type[0], 'standalone null/false type (8.2)');
        }
    }

    /**
     * The parameters between $open and $close: the type tokens (before the variable, without
     * attributes and modifiers) and all tokens of each one.
     *
     * @param PhpToken[] $t
     * @return array<int, array{type: PhpToken[], all: PhpToken[]}>
     */
    private static function parameters(array $t, int $open, int $close): array
    {
        $params = [];
        $type   = [];
        $all    = [];
        $typed  = true;
        for ($j = $open + 1; $j < $close; $j++) {
            $p = $t[$j];
            if ($p->is(T_ATTRIBUTE)) {
                $j = self::closing($t, $j, '[', ']');
                continue;
            }
            if ($p->is(['(', '['])) {
                $end = self::closing($t, $j, $p->text, $p->text === '(' ? ')' : ']');
                for ($k = $j; $k <= $end; $k++) {
                    $all[] = $t[$k];
                    if ($typed) {
                        $type[] = $t[$k];
                    }
                }
                $j = $end;
                continue;
            }
            if ($p->is(',')) {
                $params[] = ['type' => $type, 'all' => $all];
                $type     = [];
                $all      = [];
                $typed    = true;
                continue;
            }
            $all[] = $p;
            if ($p->is([T_VARIABLE, T_ELLIPSIS, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG])) {
                $typed = false;
            }
            if ($typed && !$p->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY])) {
                $type[] = $p;
            }
        }
        if ($all !== []) {
            $params[] = ['type' => $type, 'all' => $all];
        }

        return $params;
    }

    /**
     * The index of the token that closes the bracket opened at $i (T_ATTRIBUTE "#[" counts as "[").
     *
     * @param PhpToken[] $t
     */
    private static function closing(array $t, int $i, string $open, string $close): int
    {
        $depth = 0;
        for ($j = $i, $n = count($t); $j < $n; $j++) {
            if ($t[$j]->is($open) || ($open === '[' && $t[$j]->is(T_ATTRIBUTE))) {
                $depth++;
            } elseif ($t[$j]->is($close)) {
                $depth--;
                if ($depth === 0) {
                    return $j;
                }
            }
        }

        return $n - 1;
    }
}

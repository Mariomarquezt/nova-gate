<?php
/**
 * sr1015-t4-03-07: resolver rows for the request forms the integration matrix now sends
 * (tests/integration/run.sh, SR1015 07): case variants, encoded slashes, rest_route as an
 * array and index.php path-info. WordPress matches REST routes without regard to case, so a
 * case variant of a link route must never open the gate: the link pattern stays case-exact.
 */

declare(strict_types=1);

namespace NovaGate\Tests\Unit;

use NovaGate\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Sr1015RouteVariantsTest extends TestCase
{
    private const NOW = 1_700_000_000;

    private static function key(): string
    {
        return str_repeat('k', 64);
    }

    private static function stateFor(array $server, array $get = [], array $post = [], ?string $header = null): string
    {
        return Gate::decide([
            'key_hash' => Gate::hash_key(self::key()),
            'header'   => $header,
            'route'    => Gate::resolve_route($server, $get, $post, '', 'wp-json'),
            'now'      => self::NOW,
        ]);
    }

    /** [server, get, post] for each keyless form; every one must stay locked. */
    public static function keylessForms(): iterable
    {
        yield 'MCP upper-case' => [['REQUEST_URI' => '/wp-json/MCP/Novamira'], [], []];
        yield 'MCP all caps' => [['REQUEST_URI' => '/wp-json/MCP/NOVAMIRA'], [], []];
        yield 'MCP rest_route upper-case' => [['REQUEST_URI' => '/index.php?rest_route=/MCP/Novamira'], ['rest_route' => '/MCP/Novamira'], []];
        yield 'MCP encoded slash in the path' => [['REQUEST_URI' => '/wp-json/mcp%2Fnovamira'], [], []];
        yield 'MCP encoded slash in the path, upper-case' => [['REQUEST_URI' => '/wp-json/mcp%2FNovamira'], [], []];
        yield 'MCP rest_route array' => [['REQUEST_URI' => '/index.php?rest_route[]=/mcp/novamira'], ['rest_route' => ['/mcp/novamira']], []];
        yield 'link rest_route array' => [['REQUEST_URI' => '/index.php?rest_route[]=/novamira/v1/upload'], ['rest_route' => ['/novamira/v1/upload']], []];
        yield 'link rest_route array in the body' => [['REQUEST_URI' => '/index.php'], [], ['rest_route' => ['/novamira/v1/upload']]];
        yield 'MCP index.php path-info' => [['REQUEST_URI' => '/index.php/wp-json/mcp/novamira'], [], []];
        yield 'MCP index.php path-info, upper-case' => [['REQUEST_URI' => '/index.php/wp-json/MCP/Novamira'], [], []];
        yield 'link upper-case' => [['REQUEST_URI' => '/wp-json/NOVAMIRA/v1/upload'], [], []];
        yield 'link mixed case' => [['REQUEST_URI' => '/wp-json/novamira/V1/Upload'], [], []];
        yield 'link admin-access upper-case' => [['REQUEST_URI' => '/wp-json/novamira/v1/ADMIN-ACCESS'], [], []];
        yield 'link upper-case rest_route' => [['REQUEST_URI' => '/index.php?rest_route=/NOVAMIRA/v1/upload'], ['rest_route' => '/NOVAMIRA/v1/upload'], []];
        yield 'link upper-case path-info' => [['REQUEST_URI' => '/index.php/wp-json/Novamira/v1/upload'], [], []];
        yield 'link encoded slash in the path' => [['REQUEST_URI' => '/wp-json/novamira%2Fv1%2Fupload'], [], []];
        yield 'link encoded slash, upper-case' => [['REQUEST_URI' => '/wp-json/novamira%2FV1%2Fupload'], [], []];
    }

    #[DataProvider('keylessForms')]
    public function test_keyless_form_is_locked(array $server, array $get, array $post): void
    {
        self::assertSame(Gate::LOCKED, self::stateFor($server, $get, $post));
    }

    #[DataProvider('keylessForms')]
    public function test_same_form_with_the_key_is_open(array $server, array $get, array $post): void
    {
        // Positive control: the key opens every form, so the locked rows above are not vacuous.
        self::assertSame(Gate::OPEN_KEY, self::stateFor($server, $get, $post, self::key()));
    }

    public function test_rest_route_array_resolves_to_no_route(): void
    {
        self::assertNull(Gate::resolve_route(['REQUEST_URI' => '/index.php'], ['rest_route' => ['/mcp/novamira']], [], '', 'wp-json'));
        self::assertNull(Gate::resolve_route(['REQUEST_URI' => '/index.php'], [], ['rest_route' => ['/novamira/v1/upload']], '', 'wp-json'));
    }

    public function test_the_case_exact_link_route_is_still_open_link(): void
    {
        // Control for the case rows: only the exact lower-case link route is a link.
        self::assertSame(Gate::OPEN_LINK, self::stateFor(['REQUEST_URI' => '/wp-json/novamira/v1/upload']));
        self::assertSame(Gate::OPEN_LINK, self::stateFor(['REQUEST_URI' => '/index.php/wp-json/novamira/v1/upload']));
    }
}

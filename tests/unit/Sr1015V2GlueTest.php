<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Review-fix rows in the WordPress glue (includes/hooks.php):
 * - fx-12: a plugin that changes the REST prefix after Nova Gate loaded must not keep a
 *   one-time link open for a request that is no longer that link route.
 * - v2-c1: with a persistent object cache, a cached switch '1' over a database '0' must
 *   not outlive self-heal or the removal of the last key.
 * Each scenario runs in its own PHP process. The fake options API copies what WordPress
 * does with the option cache: update_option() returns before its cache write when the
 * database row does not change, and delete_option() returns early when there is no row.
 */
final class Sr1015V2GlueTest extends TestCase
{
    /** Run $scenario after loading and booting the plugin; it must echo one JSON value. */
    private function run_scenario(string $scenario): mixed
    {
        $root    = var_export(dirname(__DIR__, 2), true);
        $harness = <<<'CODE'
<?php
namespace {
define('ABSPATH', '/unused/');
define('NOVA_GATE_FILE', __FILE__);
// The database rows (all autoloaded) and the shared object cache ('alloptions' + single keys).
$GLOBALS['db'] = [
    'nova_gate_salt' => 'stored-gate-salt',
    'nova_gate_keys' => ['hub' => ['label' => 'Hub', 'hash' => hash('sha256', str_repeat('a', 64)), 'created' => 1]],
    'novamira_ai_abilities_enabled' => '0',
];
$GLOBALS['cache'] = [];
$GLOBALS['hooks'] = [];
$GLOBALS['cache_deletes'] = [];
function fire($name, ...$args) { foreach ($GLOBALS['hooks'][$name] ?? [] as $fn) { $fn(...$args); } }
function filter($name, $value, ...$args) { foreach ($GLOBALS['hooks'][$name] ?? [] as $fn) { $value = $fn($value, ...$args); } return $value; }
function wp_load_alloptions() {
    if (!array_key_exists('alloptions', $GLOBALS['cache'])) { $GLOBALS['cache']['alloptions'] = $GLOBALS['db']; }
    return $GLOBALS['cache']['alloptions'];
}
function maybe_unserialize($v) { return $v; }
function get_option($k, $default = false) {
    $pre = filter('pre_option_' . $k, false, $k, $default);
    if ($pre !== false) { return $pre; }
    $all = wp_load_alloptions();
    if (array_key_exists($k, $all)) { return $all[$k]; }
    if (array_key_exists($k, $GLOBALS['cache'])) { return $GLOBALS['cache'][$k]; }
    return $default;
}
function add_option($k, $v, $deprecated = '', $autoload = null) {
    if (array_key_exists($k, $GLOBALS['db'])) { return false; }
    $GLOBALS['db'][$k] = $v;
    if (array_key_exists('alloptions', $GLOBALS['cache'])) { $GLOBALS['cache']['alloptions'][$k] = $v; }
    fire('add_option_' . $k, $k, $v);
    return true;
}
function update_option($k, $v, $autoload = null) {
    $old = get_option($k);
    $v = filter('pre_update_option_' . $k, $v, $old, $k);
    if ($v === $old) { return false; }
    if (!array_key_exists($k, $GLOBALS['db'])) { return add_option($k, $v, '', $autoload); }
    if ($GLOBALS['db'][$k] === $v) { return false; } // No row changed: WordPress returns before its cache write.
    $GLOBALS['db'][$k] = $v;
    if (array_key_exists('alloptions', $GLOBALS['cache'])) { $GLOBALS['cache']['alloptions'][$k] = $v; }
    fire('update_option_' . $k, $old, $v, $k);
    return true;
}
function delete_option($k) {
    if (!array_key_exists($k, $GLOBALS['db'])) { return false; } // No row: WordPress returns before its cache work.
    unset($GLOBALS['db'][$k], $GLOBALS['cache'][$k]);
    if (array_key_exists('alloptions', $GLOBALS['cache'])) { unset($GLOBALS['cache']['alloptions'][$k]); }
    fire('delete_option_' . $k, $k);
    fire('deleted_option', $k);
    return true;
}
function wp_cache_delete($key, $group) { $GLOBALS['cache_deletes'][] = $key; unset($GLOBALS['cache'][$key]); return true; }
function add_filter($k, $fn, $priority = 10, $args = 1) { $GLOBALS['hooks'][$k][] = $fn; $GLOBALS['priorities'][$k][] = $priority; }
function add_action($k, $fn, $priority = 10, $args = 1) { add_filter($k, $fn, $priority, $args); }
function register_deactivation_hook(...$args) {}
function is_admin() { return false; }
function __($text, $domain = '') { return $text; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function home_url() { return 'https://site.example.test'; }
// fx-12: the REST prefix as rest_get_url_prefix() returns it at the moment of the call.
function rest_get_url_prefix() { return $GLOBALS['rest_prefix'] ?? 'wp-json'; }
class WP_Error {
    public function __construct(public $code = '', public $message = '', public $data = null) {}
    public function get_error_code() { return $this->code; }
}
}
namespace NovaGate {
function with_lock($name, $fn, $busy) { return $fn(); }
class FreshReadFailed extends \RuntimeException {}
function fresh_option($name) { return $GLOBALS['db'][$name] ?? null; }
function db_option($name) { return fresh_option($name); }
function db_options(array $names) { return array_intersect_key($GLOBALS['db'], array_flip($names)); }
}
namespace {
$_SERVER = ['REMOTE_ADDR' => '10.0.0.7', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/'];
$_GET = [];
$_POST = [];
CODE;
        $harness .= "\nforeach (['class-gate.php', 'class-limiter.php', 'class-address.php', 'class-label.php', 'hooks.php', 'keys.php'] as \$file) {\n"
            . "    require $root . '/includes/' . \$file;\n}\n"
            . $scenario . "\n}\n";

        $process = proc_open([PHP_BINARY], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], $harness);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . $output);

        return json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR);
    }

    // ------------------------------------------------------------------ fx-12

    /** A link request that a late REST prefix change turns into a non-REST request is locked from then on. */
    public function testFx12LatePrefixChangeLocksTheLinkRequest(): void
    {
        self::assertSame(
            ['open_link', '1', 'locked', '0', 'locked', 'locked'],
            $this->run_scenario(<<<'CODE'
$_SERVER['REQUEST_URI'] = '/wp-json/novamira/v1/upload';
NovaGate\boot(true);
$out = [NovaGate\state(), get_option('novamira_ai_abilities_enabled')];
$GLOBALS['rest_prefix'] = 'api'; // A plugin that loaded after Nova Gate filters rest_url_prefix.
fire('init');
$out[] = NovaGate\state();
$out[] = get_option('novamira_ai_abilities_enabled');
NovaGate\reset_state();
$out[] = NovaGate\state();
$GLOBALS['rest_prefix'] = 'wp-json'; // Locked for the rest of the request, whatever comes next.
NovaGate\reset_state();
$out[] = NovaGate\state();
echo json_encode($out);
CODE)
        );
    }

    /** The same check also runs at parse_request, before WordPress serves a REST request (priority 10). */
    public function testFx12PrefixChangedAfterInitIsCaughtAtParseRequest(): void
    {
        self::assertSame(
            ['open_link', 'open_link', 'locked', true],
            $this->run_scenario(<<<'CODE'
$_SERVER['REQUEST_URI'] = '/wp-json/novamira/v1/admin-access/abc';
NovaGate\boot(true);
$out = [NovaGate\state()];
fire('init');
$out[] = NovaGate\state();
$GLOBALS['rest_prefix'] = 'api';
fire('parse_request', new stdClass());
$out[] = NovaGate\state();
$i = array_search('NovaGate\\recheck_link_route', $GLOBALS['hooks']['parse_request'] ?? [], true);
$out[] = $i !== false && $GLOBALS['priorities']['parse_request'][$i] < 10;
echo json_encode($out);
CODE)
        );
    }

    /** No change for normal sites: same prefix, the link stays open; a key or a manual open is never touched. */
    public function testFx12OnlyARevokedLinkRouteIsLocked(): void
    {
        self::assertSame(
            ['open_link', 'open_key', 'open_manual'],
            $this->run_scenario(<<<'CODE'
$_SERVER['REQUEST_URI'] = '/wp-json/novamira/v1/upload';
NovaGate\boot(true);
NovaGate\state();
fire('init');
fire('parse_request', new stdClass());
$out = [NovaGate\state()];
// A request with a right key: a late prefix change does not lock it.
NovaGate\Runtime::$state = null;
NovaGate\Runtime::$key_header = null;
$_SERVER['HTTP_X_NOVA_GATE_KEY'] = str_repeat('a', 64);
$GLOBALS['rest_prefix'] = 'api';
fire('init');
$out[] = NovaGate\state();
// A manual open: not a link either.
NovaGate\Runtime::$state = null;
NovaGate\Runtime::$key_header = null;
unset($_SERVER['HTTP_X_NOVA_GATE_KEY']);
$GLOBALS['db']['nova_gate_open_until'] = time() + 600;
unset($GLOBALS['cache']['alloptions']);
fire('parse_request', new stdClass());
$out[] = NovaGate\state();
echo json_encode($out);
CODE)
        );
    }

    // ------------------------------------------------------------------ v2-c1

    /** The cache says '1' and the domain, the database says '0' and no domain: self-heal leaves no stale copy. */
    public function testV2c1SelfHealClearsACacheOnlySwitch(): void
    {
        self::assertSame(
            ['0', '<absent>', '0', '<absent>', '0'],
            $this->run_scenario(<<<'CODE'
$GLOBALS['cache']['alloptions'] = $GLOBALS['db'] + ['novamira_ai_abilities_domain' => 'site.example.test'];
$GLOBALS['cache']['alloptions']['novamira_ai_abilities_enabled'] = '1';
NovaGate\boot(true);
NovaGate\state();
fire('init'); // self_heal()
$all = wp_load_alloptions();
$out = [
    $GLOBALS['db']['novamira_ai_abilities_enabled'],
    array_key_exists('novamira_ai_abilities_domain', $GLOBALS['db']) ? 'row' : '<absent>',
    (string) ($all['novamira_ai_abilities_enabled'] ?? '<absent>'),
    (string) ($all['novamira_ai_abilities_domain'] ?? '<absent>'),
];
// Later the gate becomes inactive without any hook (the wp-config constant way): Novamira's read
// passes through to the cache, which must say '0'.
$GLOBALS['db']['nova_gate_keys'] = null;
unset($GLOBALS['db']['nova_gate_keys'], $GLOBALS['cache']['alloptions']['nova_gate_keys']);
NovaGate\reset_state();
$out[] = (string) get_option('novamira_ai_abilities_enabled');
echo json_encode($out);
CODE)
        );
    }

    /** The last key is removed while the cache still says '1' (no self-heal ran in between): Novamira then reads '0'. */
    public function testV2c1RemovingTheLastKeyLeavesNoStaleSwitch(): void
    {
        self::assertSame(
            [true, 'inactive', '0', '<absent>'],
            $this->run_scenario(<<<'CODE'
NovaGate\boot(true);
NovaGate\state();
$GLOBALS['cache']['alloptions'] = wp_load_alloptions();
$GLOBALS['cache']['alloptions']['novamira_ai_abilities_enabled'] = '1';
$GLOBALS['cache']['alloptions']['novamira_ai_abilities_domain'] = 'site.example.test';
$removed = NovaGate\remove_key('hub');
echo json_encode([
    $removed,
    NovaGate\state(),
    (string) get_option('novamira_ai_abilities_enabled'),
    (string) (get_option('novamira_ai_abilities_domain') ?: '<absent>'),
]);
CODE)
        );
    }

    /** A real '1' in the database and cache is healed as before; a healthy site drops no cache entry. */
    public function testV2c1NormalHealAndHealthySiteAreUnchanged(): void
    {
        self::assertSame(
            [['0', '0', '<absent>'], []],
            $this->run_scenario(<<<'CODE'
// Healthy: database and cache both '0'. self_heal() must not touch the cache.
NovaGate\boot(true);
NovaGate\state();
fire('init');
$healthy = $GLOBALS['cache_deletes'];
// A real '1' in the database (and so in the cache).
$GLOBALS['db']['novamira_ai_abilities_enabled'] = '1';
$GLOBALS['db']['novamira_ai_abilities_domain'] = 'site.example.test';
unset($GLOBALS['cache']['alloptions']);
fire('init');
$all = wp_load_alloptions();
echo json_encode([[
    $GLOBALS['db']['novamira_ai_abilities_enabled'],
    (string) ($all['novamira_ai_abilities_enabled'] ?? '<absent>'),
    (string) ($all['novamira_ai_abilities_domain'] ?? '<absent>'),
], $healthy]);
CODE)
        );
    }
}

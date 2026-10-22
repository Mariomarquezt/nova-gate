<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Regression tests for sr1015 / fx rows whose WordPress glue had only integration
 * coverage: the key table under its lock (fx-05b), the empty v0.1.0 hash (fx-10),
 * `wp nova-gate key list / add` (fx-14, fx-15) and an undefined NOVA_GATE_IP_HEADER
 * (fx-23). Each scenario runs in its own PHP process with a minimal WordPress seam.
 */
final class Sr1015V1GlueTest extends TestCase
{
    /** The hash of an invented test key (64 x "a"). */
    private static function hub_hash(): string
    {
        return hash('sha256', str_repeat('a', 64));
    }

    /** Run $scenario after loading the plugin files; it must echo one JSON value. */
    private function run_scenario(string $scenario): mixed
    {
        $root    = var_export(dirname(__DIR__, 2), true);
        $harness = <<<'CODE'
<?php
namespace {
define('ABSPATH', '/unused/');
define('NOVA_GATE_FILE', __FILE__);
$GLOBALS['options'] = ['nova_gate_salt' => 'stored-gate-salt'];
$GLOBALS['hooks'] = [];
$GLOBALS['writes'] = [];
function wp_load_alloptions() { return array_diff_key($GLOBALS['options'], $GLOBALS['not_autoloaded'] ?? []); }
function maybe_unserialize($v) { return $v; }
function get_option($k, $default = false) { return array_key_exists($k, $GLOBALS['options']) ? $GLOBALS['options'][$k] : $default; }
function add_option($k, $v, $deprecated = '', $autoload = null) {
    if (array_key_exists($k, $GLOBALS['options'])) { return false; }
    $GLOBALS['options'][$k] = $v;
    return true;
}
function update_option($k, $v, $autoload = null) { $GLOBALS['writes'][$k][] = $v; $GLOBALS['options'][$k] = $v; return true; }
function delete_option($k) { $GLOBALS['deletes'][] = $k; unset($GLOBALS['options'][$k]); return true; }
function wp_cache_delete($key, $group) {}
function add_filter($k, $fn, $priority = 10, $args = 1) { $GLOBALS['hooks'][$k][] = $fn; }
function add_action($k, $fn, $priority = 10, $args = 1) { add_filter($k, $fn, $priority, $args); }
function register_deactivation_hook(...$args) {}
function is_admin() { return false; }
function __($text, $domain = '') { return $text; }
function esc_html($text) { return htmlspecialchars((string) $text); }
function esc_attr($text) { return htmlspecialchars((string) $text); }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function home_url() { return 'https://site.example.test'; }
function rest_get_url_prefix() { return 'wp-json'; }
class WP_Error {
    public function __construct(public $code = '', public $message = '', public $data = null) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
class WP_CLI {
    public static function add_command(...$args) {}
    public static function error($message) { throw new RuntimeException((string) $message, 1); }
    public static function success($message) { $GLOBALS['cli'][] = 'Success: ' . $message; }
    public static function warning($message) { $GLOBALS['cli_warnings'][] = $message; }
    public static function line($message = '') { $GLOBALS['cli'][] = $message; }
    public static function confirm($message, $assoc_args = []) {}
}
}
namespace WP_CLI\Utils {
function format_items($format, $items, $fields) { $GLOBALS['cli_rows'] = $items; }
function get_flag_value($assoc_args, $flag, $default = null) { return $assoc_args[$flag] ?? $default; }
}
namespace NovaGate {
// The real lock is covered by Sr1015V1LockTest; here it only records its name and can be busy.
function with_lock($name, $fn, $busy) {
    $GLOBALS['locked'][] = $name;
    if (!empty($GLOBALS['busy'])) { return $busy(); }
    try { return $fn(); } catch (FreshReadFailed $e) { return $busy(); }
}
class FreshReadFailed extends \RuntimeException {}
// The database row, which may differ from the cached option a request already holds.
function fresh_option($name) {
    $GLOBALS['fresh_reads'][] = $name;
    if (!empty($GLOBALS['fresh_read_failed'])) { throw new FreshReadFailed('SELECT failed'); }
    return array_key_exists($name, $GLOBALS['fresh'] ?? []) ? $GLOBALS['fresh'][$name] : \get_option($name, null);
}
function db_option($name) { return fresh_option($name); }
function db_options(array $names) {
    $found = [];
    foreach ($names as $name) { $v = fresh_option($name); if ($v !== null) { $found[$name] = $v; } }
    return $found;
}
}
namespace {
CODE;
        $harness .= "\nforeach (['class-gate.php', 'class-limiter.php', 'class-address.php', 'class-label.php', 'hooks.php', 'class-admin.php', 'keys.php'] as \$file) {\n"
            . "    if (is_file($root . '/includes/' . \$file)) { require $root . '/includes/' . \$file; }\n}\n"
            . '$cli_file = ' . $root . " . '/includes/class-cli.php';\n"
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

    private static function entry(string $hash): array
    {
        return ['label' => 'test', 'hash' => $hash, 'created' => 1];
    }

    // ------------------------------------------------------------------ fx-05b

    /** sr1015-t1-01-06 / t2-02-01: an add must start from the database row, not a stale copy, so a removed key cannot come back. */
    public function testFx05bAddStartsFromTheFreshKeyTableUnderTheKeysLock(): void
    {
        $victim   = str_repeat('1', 64);
        $scenario = '$GLOBALS["options"]["nova_gate_keys"] = ' . var_export(['base' => self::entry(self::hub_hash()), 'victim' => self::entry($victim)], true) . ';'
            . '$GLOBALS["fresh"]["nova_gate_keys"] = ' . var_export(['base' => self::entry(self::hub_hash())], true) . ';' . <<<'CODE'
$key = NovaGate\add_key('new-hub', 'New hub');
$hashes = array_column($GLOBALS['options']['nova_gate_keys'], 'hash');
echo json_encode([
    is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) === 1,
    array_keys($GLOBALS['options']['nova_gate_keys']),
    in_array(str_repeat('1', 64), $hashes, true),
    $GLOBALS['locked'] ?? [],
    in_array('nova_gate_keys', $GLOBALS['fresh_reads'] ?? [], true),
]);
CODE;
        self::assertSame([true, ['base', 'new-hub'], false, ['keys'], true], $this->run_scenario($scenario));
    }

    /** A remove also starts from the database row, so a key another writer just added is not lost. */
    public function testFx05bRemoveStartsFromTheFreshKeyTableUnderTheKeysLock(): void
    {
        $other    = str_repeat('2', 64);
        $scenario = '$GLOBALS["options"]["nova_gate_keys"] = ' . var_export(['base' => self::entry(self::hub_hash()), 'victim' => self::entry(str_repeat('1', 64))], true) . ';'
            . '$GLOBALS["fresh"]["nova_gate_keys"] = ' . var_export(['base' => self::entry(self::hub_hash()), 'victim' => self::entry(str_repeat('1', 64)), 'other' => self::entry($other)], true) . ';' . <<<'CODE'
$result = NovaGate\remove_key('victim');
echo json_encode([$result, array_keys($GLOBALS['options']['nova_gate_keys']), $GLOBALS['locked'] ?? []]);
CODE;
        self::assertSame([true, ['base', 'other'], ['keys']], $this->run_scenario($scenario));
    }

    /** Busy lock or failed fresh read: a WP_Error `busy` and no write, never a silent loss. */
    public function testFx05bBusyOrFailedReadChangesNothing(): void
    {
        $scenario = '$GLOBALS["options"]["nova_gate_keys"] = ' . var_export(['base' => self::entry(self::hub_hash())], true) . ';' . <<<'CODE'
$out = [];
foreach (['busy', 'fresh_read_failed'] as $switch) {
    $GLOBALS[$switch] = true;
    $add = NovaGate\add_key('new-hub', 'New hub');
    $remove = NovaGate\remove_key('base');
    $out[] = [$add instanceof WP_Error ? $add->get_error_code() : $add, $remove instanceof WP_Error ? $remove->get_error_code() : $remove];
    $GLOBALS[$switch] = false;
}
echo json_encode([$out, $GLOBALS['writes'], $GLOBALS['deletes'] ?? [], array_keys($GLOBALS['options']['nova_gate_keys'])]);
CODE;
        self::assertSame([[['busy', 'busy'], ['busy', 'busy']], [], [], ['base']], $this->run_scenario($scenario));
    }

    // ------------------------------------------------------------------ fx-10

    /** sr1015 fx-10: an empty v0.1.0 hash keeps the gate active, so it must be listed and removable. */
    public function testFx10EmptyLegacyHashIsListedAndRemovable(): void
    {
        self::assertSame([
            true,
            ['default' => ['label' => 'Empty legacy key (cannot match; add a key)', 'created' => 0]],
            true,
            false,
            false,
        ], $this->run_scenario(<<<'CODE'
$GLOBALS['options']['nova_gate_key_hash'] = '';
$active = NovaGate\is_active();
$list = NovaGate\list_keys();
$removed = NovaGate\remove_key('default');
echo json_encode([$active, $list, $removed, array_key_exists('nova_gate_key_hash', $GLOBALS['options']), NovaGate\is_active()]);
CODE));
    }

    /** An empty v0.1.0 hash opens nothing, so the first real key still forces Novamira's switch off. */
    public function testFx10FirstRealKeyNextToAnEmptyLegacyHashLocksTheSwitch(): void
    {
        self::assertSame(['0', false], $this->run_scenario(<<<'CODE'
$GLOBALS['options']['nova_gate_key_hash'] = '';
$GLOBALS['options']['novamira_ai_abilities_enabled'] = '1';
$GLOBALS['options']['novamira_ai_abilities_domain'] = 'site.example.test';
NovaGate\add_key('hub', 'Hub');
echo json_encode([$GLOBALS['options']['novamira_ai_abilities_enabled'], array_key_exists('novamira_ai_abilities_domain', $GLOBALS['options'])]);
CODE));
    }

    // ------------------------------------------------------------------ fx-14

    /** sr1015-t2-02-07: in constant mode `key list` shows the constant's entries, never the ignored option keys. */
    public function testFx14KeyListInConstantModeListsOnlyTheConstant(): void
    {
        $scenario = 'define("NOVA_GATE_KEY_HASH", ' . var_export(self::hub_hash() . ', not-a-hash', true) . ');'
            . '$GLOBALS["options"]["nova_gate_keys"] = ' . var_export(['option-key' => ['label' => 'ignored', 'hash' => str_repeat('3', 64), 'created' => 0]], true) . ';' . <<<'CODE'
define('WP_CLI', true);
require $cli_file;
(new NovaGate\CLI_Keys())->list([], ['format' => 'json']);
$rows = $GLOBALS['cli_rows'] ?? [];
echo json_encode([
    $rows,
    str_contains(implode(' ', $GLOBALS['cli_warnings'] ?? []), 'NOVA_GATE_KEY_HASH'),
    str_contains(json_encode($rows), hash('sha256', str_repeat('a', 64))),
]);
CODE;
        self::assertSame([
            [
                ['id' => 'const-1', 'label' => 'from wp-config.php', 'created' => '-'],
                ['id' => 'const-2', 'label' => 'from wp-config.php (not a valid SHA-256 hash; matches no key)', 'created' => '-'],
            ],
            true,
            false,
        ], $this->run_scenario($scenario));
    }

    // ------------------------------------------------------------------ fx-15

    /** sr1015-t2-02-08: `key add --hash --porcelain` prints nothing; without --porcelain only the Success line. */
    public function testFx15KeyAddHashOutput(): void
    {
        $scenario = '$hash = ' . var_export(self::hub_hash(), true) . ';' . <<<'CODE'
define('WP_CLI', true);
require $cli_file;
$command = new NovaGate\CLI_Keys();
$GLOBALS['cli'] = [];
$command->add(['quiet'], ['hash' => $hash, 'porcelain' => true]);
$quiet = $GLOBALS['cli'];
$GLOBALS['cli'] = [];
$command->add(['loud'], ['hash' => str_repeat('4', 64)]);
$loud = $GLOBALS['cli'];
$GLOBALS['cli'] = [];
$command->add(['plain'], ['porcelain' => true]);
$plain = $GLOBALS['cli'];
echo json_encode([
    $quiet,
    $loud,
    count($plain) === 1 && preg_match('/^[a-f0-9]{64}$/D', (string) $plain[0]) === 1,
    $GLOBALS['options']['nova_gate_keys']['quiet']['hash'] ?? null,
]);
CODE;
        self::assertSame([[], ['Success: Key "loud" stored from its hash.'], true, self::hub_hash()], $this->run_scenario($scenario));
    }

    // ------------------------------------------------------------------ fx-23

    /** sr1015-t4-03-13: with NOVA_GATE_IP_HEADER undefined, no forwarding header ever changes the limited address. */
    public function testFx23UndefinedIpHeaderAlwaysUsesRemoteAddr(): void
    {
        self::assertSame(['198.51.100.7', 1, 3], $this->run_scenario(<<<'CODE'
// Even with every peer trusted, an undefined header constant means REMOTE_ADDR only.
define('NOVA_GATE_TRUSTED_PROXIES', '0.0.0.0/0,::/0');
$GLOBALS['options']['nova_gate_key_hash'] = hash('sha256', str_repeat('a', 64));
$address = null;
foreach (['10.0.0.1', '10.0.0.2', '2001:db8::1'] as $spoofed) {
    $_SERVER = [
        'REMOTE_ADDR' => '198.51.100.7',
        'HTTP_X_FORWARDED_FOR' => $spoofed,
        'HTTP_X_REAL_IP' => $spoofed,
        'HTTP_CF_CONNECTING_IP' => $spoofed,
        'HTTP_X_TEST_IP' => $spoofed,
        'HTTP_X_NOVA_GATE_KEY' => 'wrong',
    ];
    $address ??= NovaGate\client_address();
    NovaGate\judge_key_header(NovaGate\configured_hashes());
}
$table = $GLOBALS['options']['nova_gate_tries'] ?? [];
$id = NovaGate\Limiter::address_id('198.51.100.7', 'stored-gate-salt');
echo json_encode([$address, count($table), $table[$id]['n'] ?? null]);
CODE));
    }
}

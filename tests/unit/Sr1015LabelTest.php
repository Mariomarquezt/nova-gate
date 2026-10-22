<?php
/**
 * sr1015-t2-02-d3-01: a key label never carries control characters (ESC, newline, NUL, DEL,
 * C1) into the key table or onto the operator's terminal through `wp nova-gate key list`.
 */

declare(strict_types=1);

namespace NovaGate\Tests\Unit;

use NovaGate\Label;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Sr1015LabelTest extends TestCase
{
    public static function labels(): iterable
    {
        yield 'plain text kept' => ['My laptop', 'My laptop'];
        yield 'ESC title sequence' => ["\e]0;X\e\\", ']0;X\\'];
        yield 'ESC colour sequence' => ["a\e[31mb", 'a[31mb'];
        yield 'newline' => ["a\nb", 'ab'];
        yield 'carriage return' => ["a\rb", 'ab'];
        yield 'tab' => ["a\tb", 'ab'];
        yield 'NUL' => ["a\0b", 'ab'];
        yield 'DEL' => ["a\x7Fb", 'ab'];
        yield 'NEL U+0085' => ["a\u{85}b", 'ab'];
        yield 'CSI U+009B' => ["a\u{9B}31mb", 'a31mb'];
        yield 'first C1 U+0080' => ["a\u{80}b", 'ab'];
        yield 'U+00A0 is not a control' => ["a\u{A0}b", "a\u{A0}b"];
        yield 'accents kept' => ['Café é', 'Café é'];
        yield 'CJK kept' => ['日本', '日本'];
        yield 'emoji kept' => ["hub \u{1F512}", "hub \u{1F512}"];
        yield 'only controls' => ["\e\n\t\0\x7F\u{85}", ''];
        yield 'empty' => ['', ''];
        // Not valid UTF-8: C0, DEL and every byte 0x80-0x9F go, byte by byte. A raw
        // 0x9B is an 8-bit CSI. The price: a valid character elsewhere in the same broken label
        // that holds such a byte is cut too (the euro sign E2 82 AC loses its 82).
        yield 'invalid UTF-8 loses C0 and DEL bytes' => ["a\xFF\e\x7Fb", "a\xFFb"];
        yield 'invalid UTF-8 loses a raw 8-bit CSI' => ["a\xFF\x9B31mb", "a\xFF31mb"];
        yield 'invalid UTF-8 loses every raw byte 0x80-0x9F' => ["\x80a\x85\xFF\x9Fb", "a\xFFb"];
        yield 'invalid UTF-8 keeps 0xA0-0xFF bytes' => ["\xA0\xC3\xFF", "\xA0\xC3\xFF"];
        yield 'invalid UTF-8 cuts a C1 byte out of a valid euro sign' => ["\u{20AC}\xFF\e1", "\xE2\xAC\xFF1"];
    }

    #[DataProvider('labels')]
    public function test_strip_controls(string $label, string $expected): void
    {
        self::assertSame($expected, Label::strip_controls($label));
    }

    public function test_every_code_point_up_to_u00ff(): void
    {
        for ($cp = 0; $cp <= 0xFF; $cp++) {
            $control = $cp <= 0x1F || ($cp >= 0x7F && $cp <= 0x9F);
            $expected = $control ? 'xy' : 'x' . mb_chr($cp, 'UTF-8') . 'y';
            self::assertSame($expected, Label::strip_controls('x' . mb_chr($cp, 'UTF-8') . 'y'), sprintf('U+%04X', $cp));
        }
    }

    /** sr1015-t2-02-d3-01: in a label that is not valid UTF-8 (the 0xFF makes it so), no byte 0x00-0x1F or 0x7F-0x9F survives. */
    public function test_every_byte_in_an_invalid_utf8_label(): void
    {
        for ($byte = 0; $byte <= 0xFF; $byte++) {
            $control  = $byte <= 0x1F || ($byte >= 0x7F && $byte <= 0x9F);
            $expected = $control ? "x\xFFy" : 'x' . chr($byte) . "\xFFy";
            self::assertSame($expected, Label::strip_controls('x' . chr($byte) . "\xFFy"), sprintf('byte 0x%02X', $byte));
        }
    }

    public function test_add_key_stores_the_label_without_control_characters(): void
    {
        self::assertSame(']0;X\\ ok', $this->request(<<<'CODE'
$result = NovaGate\add_key('ci', "\e]0;X\e\\ ok\n");
echo json_encode(is_string($result) ? $GLOBALS['options']['nova_gate_keys']['ci']['label'] : 'error');
CODE));
    }

    public function test_add_key_label_of_only_control_characters_falls_back_to_the_id(): void
    {
        self::assertSame('ci', $this->request(<<<'CODE'
$result = NovaGate\add_key('ci', "\e\n\t\x7F\u{85}");
echo json_encode(is_string($result) ? $GLOBALS['options']['nova_gate_keys']['ci']['label'] : 'error');
CODE));
    }

    public function test_add_key_cuts_at_60_characters_after_stripping(): void
    {
        self::assertSame(str_repeat('a', 60), $this->request(<<<'CODE'
$result = NovaGate\add_key('ci', str_repeat("\e", 10) . str_repeat('a', 61));
echo json_encode(is_string($result) ? $GLOBALS['options']['nova_gate_keys']['ci']['label'] : 'error');
CODE));
    }

    public function test_cli_key_add_label_is_stored_without_control_characters(): void
    {
        self::assertSame(']0;X\\', $this->request(self::CLI_STUB . <<<'CODE'
(new NovaGate\CLI_Keys())->add(['ci'], ['label' => "\e]0;X\e\\", 'porcelain' => true]);
echo json_encode($GLOBALS['options']['nova_gate_keys']['ci']['label']);
CODE));
    }

    public function test_cli_key_list_prints_an_old_stored_label_without_control_characters(): void
    {
        self::assertSame([['id' => 'ci', 'label' => 'x]0;Xy', 'created' => 'before v0.2.0']], $this->request(self::CLI_STUB . <<<'CODE'
// A row written before the fix still holds the raw label. No legacy row, so the list has one entry.
unset($GLOBALS['options']['nova_gate_key_hash']);
$GLOBALS['options']['nova_gate_keys'] = ['ci' => ['label' => "x\e]0;X\x07\ny", 'hash' => str_repeat('b', 64), 'created' => 0]];
(new NovaGate\CLI_Keys())->list([], []);
echo json_encode($GLOBALS['printed']);
CODE));
    }

    private const CLI_STUB = <<<'CODE'
define('WP_CLI', true);
class WP_CLI {
    public static function add_command(...$args) {}
    public static function error($message) { throw new RuntimeException($message, 1); }
    public static function warning($message) {}
    public static function success($message) {}
    public static function line($message = '') {}
}
require getcwd() . '/includes/class-cli.php';

CODE;

    /** Same isolated-process WordPress seam as AddressTest::request(), plus WP_CLI\Utils. */
    private function request(string $scenario): mixed
    {
        $root = var_export(dirname(__DIR__, 2), true);
        $harness = <<<'CODE'
<?php
namespace {
define('ABSPATH', '/unused/');
define('NOVA_GATE_FILE', __FILE__);
$GLOBALS['options'] = ['nova_gate_key_hash' => hash('sha256', str_repeat('a', 64)), 'nova_gate_salt' => 'stored-gate-salt'];
$GLOBALS['hooks'] = [];
$GLOBALS['writes'] = [];
function wp_load_alloptions() { return array_diff_key($GLOBALS['options'], $GLOBALS['not_autoloaded'] ?? []); }
function wp_prime_option_caches($names) {}
function maybe_unserialize($v) { return $v; }
function get_option($k, $default = false) { $GLOBALS['reads'][] = $k; return $GLOBALS['options'][$k] ?? $default; }
function add_option($k, $v, $deprecated = '', $autoload = null) {
    $GLOBALS['adds'][$k][] = [$v, $autoload];
    if (!empty($GLOBALS['fail_add'][$k])) { return false; }
    if (isset($GLOBALS['race'][$k])) {
        $GLOBALS['options'][$k] = $GLOBALS['race'][$k];
        return false;
    }
    if (array_key_exists($k, $GLOBALS['options'])) { return false; }
    $GLOBALS['options'][$k] = $v;
    return true;
}
function wp_cache_delete($key, $group) { $GLOBALS['cache_deletes'][] = [$key, $group]; }
function update_option($k, $v, $autoload = null) {
    $GLOBALS['writes'][$k] = $autoload;
    $GLOBALS['options'][$k] = $v;
    return true;
}
function delete_option($k) { $GLOBALS['deletes'][] = $k; $GLOBALS['delete_locks'][] = $GLOBALS['held_lock'] ?? null; unset($GLOBALS['options'][$k]); }
function add_filter($k, $fn, $priority = 10, $args = 1) { $GLOBALS['hooks'][$k][] = $fn; }
function add_action($k, $fn, $priority = 10, $args = 1) { add_filter($k, $fn, $priority, $args); }
function register_deactivation_hook(...$args) {}
function is_admin() { return false; }
function __($text, $domain = '') { return $text; }
function esc_html($text) { return htmlspecialchars($text); }
function esc_attr($text) { return htmlspecialchars($text); }
function esc_html__($text, $domain = '') { return esc_html($text); }
function esc_url($text) { return $text; }
function wp_kses($text, $allowed) { return $text; }
function admin_url($path) { return 'https://site.test/wp-admin/' . $path; }
class WP_Screen { public $id = 'settings_page_nova-gate'; }
function get_current_screen() { return new WP_Screen(); }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function home_url() { return 'https://site.test'; }
function rest_get_url_prefix() { return 'wp-json'; }
function wp_salt($scheme) { $GLOBALS['salt_scheme'] = $scheme; return 'generated-nonce-salt'; }
class WP_Error {
    public function __construct(public $code, public $message, public $data = null) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
class WP_REST_Request {
    public function __construct(private string $route) {}
    public function get_route() { return $this->route; }
}
class WP_User { public function exists() { return true; } }
function wp_get_current_user() { return new WP_User(); }
// Sr1015: the capability answer is set per scenario and every call is logged in order.
function current_user_can($cap) { $GLOBALS['order'][] = 'cap:' . $cap; return $GLOBALS['can'] ?? true; }
function wp_die($message = '', $title = '', $args = []) { $GLOBALS['order'][] = 'die'; throw new RuntimeException('die:' . ($args['response'] ?? '')); }
function did_action($name) { return !empty($GLOBALS['application_password']) ? 1 : 0; }
function get_current_user_id() { return 1; }
}
namespace NovaGate {
function with_lock($name, $fn, $busy) {
    $GLOBALS['locked'] = $name;
    if (!empty($GLOBALS['busy'])) { return $busy(); }
    $GLOBALS['held_lock'] = $name;
    try { return $fn(); }
    catch (FreshReadFailed $e) { return $busy(); }
    finally { unset($GLOBALS['held_lock']); }
}
class FreshReadFailed extends \RuntimeException {}
function fresh_option($name) {
    $GLOBALS['fresh_reads'][] = $name;
    if (!empty($GLOBALS['fresh_read_failed'])) { throw new FreshReadFailed('SELECT failed'); }
    return $GLOBALS['fresh'] ?? \get_option($name, null);
}// db_option(): the same database read without clearing caches; the harness records it the same way.
function db_option($name) { return fresh_option($name); }
// db_options(): one batched database read of several rows; same failure switch as fresh_option().
function db_options(array $names) {
    if (!empty($GLOBALS['fresh_read_failed'])) { throw new FreshReadFailed('SELECT failed'); }
    $found = [];
    foreach ($names as $name) { $v = \get_option($name, null); if ($v !== null) { $found[$name] = $v; } }
    return $found;
}
}
namespace WP_CLI\Utils {
function format_items($format, $rows, $fields) { $GLOBALS['printed'] = $rows; }
function get_flag_value($assoc_args, $flag, $default = null) { return $assoc_args[$flag] ?? $default; }
}
namespace {
CODE;
        $harness .= "\nrequire $root . '/includes/class-gate.php';\nrequire $root . '/includes/class-limiter.php';\n";
        $harness .= "require $root . '/includes/class-address.php';\n";
        $harness .= "require $root . '/includes/hooks.php';\nrequire $root . '/includes/class-admin.php';\nrequire $root . '/includes/keys.php';\n" . $scenario . "\n}\n";
        $process = proc_open([PHP_BINARY], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], $harness);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . $output);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }
}

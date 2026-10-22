<?php
/**
 * sr1015-t2-02-d2-02: the settings-page POST handler asks for manage_options before it
 * reads anything from $_POST. A non-admin POST still gets a 403; a non-admin view stays a no-op.
 */

declare(strict_types=1);

namespace NovaGate\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Sr1015AdminPostOrderTest extends TestCase
{
    public function test_non_admin_post_is_refused_before_post_is_read(): void
    {
        self::assertSame(['die:403', ['cap:manage_options', 'die']], $this->request(<<<'CODE'
$GLOBALS['can'] = false;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = new Sr1015LoggedPost(['nova_gate_action' => 'clear_blocks']);
echo json_encode([sr1015_run(), $GLOBALS['order']]);
CODE));
    }

    public function test_non_admin_view_is_a_no_op_and_reads_no_post(): void
    {
        self::assertSame(['returned', ['cap:manage_options']], $this->request(<<<'CODE'
$GLOBALS['can'] = false;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = new Sr1015LoggedPost([]);
echo json_encode([sr1015_run(), $GLOBALS['order']]);
CODE));
    }

    public function test_non_admin_view_without_request_method_is_a_no_op(): void
    {
        self::assertSame(['returned', ['cap:manage_options']], $this->request(<<<'CODE'
$GLOBALS['can'] = false;
unset($_SERVER['REQUEST_METHOD']);
$_POST = new Sr1015LoggedPost([]);
echo json_encode([sr1015_run(), $GLOBALS['order']]);
CODE));
    }

    public function test_admin_view_is_a_no_op(): void
    {
        self::assertSame(['returned', ['cap:manage_options', 'post']], $this->request(<<<'CODE'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = new Sr1015LoggedPost([]);
echo json_encode([sr1015_run(), $GLOBALS['order']]);
CODE));
    }

    public function test_admin_post_still_runs_the_action(): void
    {
        self::assertSame(['busy', 'cap:manage_options', true], $this->request(<<<'CODE'
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['busy'] = true;
$GLOBALS['options']['nova_gate_tries'] = ['sentinel' => []];
$_POST = new Sr1015LoggedPost(['nova_gate_action' => 'clear_blocks']);
echo json_encode([sr1015_run(), $GLOBALS['order'][0], isset($GLOBALS['options']['nova_gate_tries'])]);
CODE));
    }

    /** Same isolated-process WordPress seam as AddressTest::request(), with a logged $_POST. */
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
namespace {
function wp_unslash($value) { return $value; }
function sanitize_key($value) { return $value; }
function check_admin_referer(...$args) {}
function add_query_arg($key, $value, $url) { return $value; }
function wp_safe_redirect($url) { throw new RuntimeException($url); }
class Sr1015LoggedPost extends ArrayObject {
    public function offsetExists(mixed $key): bool { $GLOBALS['order'][] = 'post'; return parent::offsetExists($key); }
    public function offsetGet(mixed $key): mixed { $GLOBALS['order'][] = 'post'; return parent::offsetGet($key); }
}
function sr1015_run(): string {
    $GLOBALS['order'] = [];
    try { (new NovaGate\Admin())->handle_page_post(); return 'returned'; }
    catch (RuntimeException $e) { return $e->getMessage(); }
}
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

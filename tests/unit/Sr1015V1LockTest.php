<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * fr-03: includes/lock.php with a fake $wpdb. Until now only tests/probes/lock-probe.php
 * (not part of phpunit) watched these branches. A NULL or failed GET_LOCK and a failed
 * read must end in "busy", never in an unlocked write or an "empty" option.
 */
final class Sr1015V1LockTest extends TestCase
{
    /** Run $scenario with lock.php loaded and a FakeDb in $wpdb; it must echo one JSON value. */
    private function run_scenario(string $scenario): mixed
    {
        $lock    = var_export(dirname(__DIR__, 2) . '/includes/lock.php', true);
        $harness = <<<'CODE'
<?php
namespace {
define('ABSPATH', '/unused/');
function get_current_blog_id() { return 1; }
function wp_cache_delete($key, $group) { $GLOBALS['cache_deletes'][] = $key . '/' . $group; }
function get_option($name, $default = false) { return 'from-get_option'; }
function maybe_unserialize($v) { return is_string($v) && $v === 'a:1:{i:0;s:1:"x";}' ? ['x'] : $v; }
final class FakeDb {
    public string $last_error = '';
    public string $options = 'wp_options';
    public string $mode = 'ok';
    public int $released = 0;
    public mixed $row = null;
    public mixed $rows = [];
    public function suppress_errors($on) { return false; }
    public function prepare($query, ...$args) { return $query; }
    public function get_var($query) {
        $this->last_error = '';
        switch ($this->mode) {
            case 'ok': return '1';
            case 'busy': return '0';
            case 'null': return null;
            case 'lost': $this->last_error = 'Lost connection to MySQL server during query'; return null;
            case 'no-get-lock': $this->last_error = 'no such function: GET_LOCK'; return null;
        }
        return null;
    }
    public function query($query) { $this->released++; $this->last_error = ''; return 1; }
    public function get_row($query) {
        if ($this->row === 'error') { $this->last_error = 'Deadlock found'; return null; }
        $this->last_error = '';
        return $this->row;
    }
    public function get_results($query) {
        if ($this->rows === 'error') { $this->last_error = 'Deadlock found'; return null; }
        $this->last_error = '';
        return $this->rows;
    }
}
}
namespace NovaGate {
CODE;
        $harness .= "\nrequire $lock;\nglobal \$wpdb;\n\$wpdb = new \\FakeDb();\n" . $scenario . "\n}\n";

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

    /** fr-03: only a granted lock ('1') or a database without GET_LOCK runs the writer. */
    public function testFr03OnlyAGrantedLockRunsTheWriter(): void
    {
        self::assertSame([
            'ok'          => ['RAN', 1],
            'busy'        => ['BUSY', 0],
            'null'        => ['BUSY', 0],
            'lost'        => ['BUSY', 0],
            'no-get-lock' => ['RAN', 0],
        ], $this->run_scenario(<<<'CODE'
$out = [];
foreach (['ok', 'busy', 'null', 'lost', 'no-get-lock'] as $mode) {
    $wpdb->mode = $mode;
    $wpdb->released = 0;
    $out[$mode] = [with_lock('keys', fn () => 'RAN', fn () => 'BUSY'), $wpdb->released];
}
echo json_encode($out);
CODE));
    }

    /** fr-03: a failed fresh read inside the lock is "busy" (never saved back as empty), and the lock is released. */
    public function testFr03FailedReadInsideTheLockIsBusyAndReleases(): void
    {
        self::assertSame(['BUSY', 1, 'BUSY', 1, 'boom'], $this->run_scenario(<<<'CODE'
$wpdb->row = 'error';
$wpdb->mode = 'ok';
$locked = with_lock('tries', fn () => fresh_option('nova_gate_tries') ?? 'EMPTY', fn () => 'BUSY');
$released = $wpdb->released;
$wpdb->mode = 'no-get-lock';
$unlocked = with_lock('tries', fn () => fresh_option('nova_gate_tries') ?? 'EMPTY', fn () => 'BUSY');
// Any other exception still releases the lock and reaches the caller.
$wpdb->mode = 'ok';
$wpdb->released = 0;
try { with_lock('keys', function () { throw new \LogicException('boom'); }, fn () => 'BUSY'); $message = ''; }
catch (\LogicException $e) { $message = $e->getMessage(); }
echo json_encode([$locked, $released, $unlocked, $wpdb->released, $message]);
CODE));
    }

    /** fr-03: fresh_option() drops every cached copy and reads the row; absent = null, failed = exception. */
    public function testFr03FreshReadsTellAbsentFromFailed(): void
    {
        self::assertSame([
            ['nova_gate_keys/options', 'alloptions/options', 'notoptions/options'],
            null,
            ['x'],
            'FreshReadFailed',
            ['nova_gate_keys' => ['x']],
            'FreshReadFailed',
        ], $this->run_scenario(<<<'CODE'
$wpdb->row = null;
$absent = fresh_option('nova_gate_keys');
$deletes = $GLOBALS['cache_deletes'];
$wpdb->row = (object) ['option_value' => 'a:1:{i:0;s:1:"x";}'];
$value = db_option('nova_gate_keys');
$wpdb->row = 'error';
try { db_option('nova_gate_keys'); $failed = 'returned'; } catch (FreshReadFailed $e) { $failed = 'FreshReadFailed'; }
$wpdb->rows = [(object) ['option_name' => 'nova_gate_keys', 'option_value' => 'a:1:{i:0;s:1:"x";}']];
$many = db_options(['nova_gate_keys', 'nova_gate_key_hash']);
$wpdb->rows = 'error';
try { db_options(['nova_gate_keys']); $many_failed = 'returned'; } catch (FreshReadFailed $e) { $many_failed = 'FreshReadFailed'; }
echo json_encode([$deletes, $absent, $value, $failed, $many, $many_failed]);
CODE));
    }
}

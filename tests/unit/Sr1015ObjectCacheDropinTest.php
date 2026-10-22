<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * sr1015-t4-03-09: the test-only persistent object cache drop-in
 * (tests/fixtures/object-cache/object-cache.php). The integration checks rely on it to share
 * cached values between PHP processes and to keep non-persistent groups in one request only.
 * Each step runs in its own PHP process, like two separate web or WP-CLI requests.
 */
final class Sr1015ObjectCacheDropinTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/nova-test-oc-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    public function testPersistentGroupIsSharedBetweenProcesses(): void
    {
        $this->process('wp_cache_set("alloptions", ["a" => "1"], "options"); echo json_encode(true);');

        self::assertSame([['a' => '1'], true], $this->process('$found = null; $v = wp_cache_get("alloptions", "options", false, $found); echo json_encode([$v, $found]);'));
    }

    public function testNonPersistentGroupStaysInOneProcess(): void
    {
        $same = $this->process('wp_cache_add_non_persistent_groups(["counts"]); wp_cache_set("k", "v", "counts"); echo json_encode(wp_cache_get("k", "counts"));');
        self::assertSame('v', $same);

        $next = $this->process('wp_cache_add_non_persistent_groups(["counts"]); $found = null; $v = wp_cache_get("k", "counts", false, $found); echo json_encode([$v, $found]);');
        self::assertSame([false, false], $next);
    }

    public function testDeleteInOneProcessIsSeenByTheNext(): void
    {
        $this->process('wp_cache_set("nova_gate_open_until", 4102444800, "options"); echo json_encode(true);');
        $this->process('echo json_encode(wp_cache_delete("nova_gate_open_until", "options"));');

        self::assertSame([false, false], $this->process('$found = null; $v = wp_cache_get("nova_gate_open_until", "options", false, $found); echo json_encode([$v, $found]);'));
    }

    public function testFlushEmptiesTheSharedStore(): void
    {
        $this->process('wp_cache_set("x", 1, "options"); wp_cache_set("y", 2, "default"); echo json_encode(true);');
        $this->process('echo json_encode(wp_cache_flush());');

        self::assertSame([false, false], $this->process('echo json_encode([wp_cache_get("x", "options"), wp_cache_get("y")]);'));
    }

    public function testAddReplaceIncrDecr(): void
    {
        $result = $this->process(<<<'CODE'
$out = [];
$out[] = wp_cache_replace("n", 5, "g");   // absent: false
$out[] = wp_cache_add("n", 5, "g");       // true
$out[] = wp_cache_add("n", 9, "g");       // exists: false
$out[] = wp_cache_incr("n", 2, "g");      // 7
$out[] = wp_cache_decr("n", 10, "g");     // floors at 0
$out[] = wp_cache_replace("n", 3, "g");   // true
echo json_encode($out);
CODE);
        self::assertSame([false, true, false, 7, 0, true], $result);
        self::assertSame(3, $this->process('echo json_encode(wp_cache_get("n", "g"));'));
    }

    public function testExpiredEntryIsAMiss(): void
    {
        $this->process('wp_cache_set("t", "v", "g", 1); echo json_encode(true);');
        sleep(2);

        self::assertFalse($this->process('echo json_encode(wp_cache_get("t", "g"));'));
    }

    /** @return mixed */
    private function process(string $code)
    {
        $file    = var_export(dirname(__DIR__, 2) . '/tests/fixtures/object-cache/object-cache.php', true);
        $dir     = var_export($this->dir, true);
        $harness = "<?php\ndefine('NOVA_TEST_OC_DIR', $dir);\nrequire $file;\nwp_cache_init();\n$code\n";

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

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach ((array) scandir($path) as $name) {
                if (is_string($name) && $name !== '.' && $name !== '..') {
                    $this->remove($path . '/' . $name);
                }
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }
}

<?php
/**
 * Nova Gate test fixture: a persistent object cache drop-in WITHOUT Redis or Memcached.
 *
 * TEST-ONLY. Not part of the plugin. tests/integration/checks-30-surfaces-cache.sh copies this
 * file to wp-content/object-cache.php for one section and removes it at the end
 * (sr1015-t4-03-09). It is OFF for the rest of the suite.
 *
 * Every persistent entry is one file under wp-content/cache/nova-test-oc/<group-md5>/<key-md5>.php,
 * shared by every PHP process (the web server and WP-CLI), so a value cached by one request is
 * read by the next one, like Redis would. Non-persistent groups live in the request only.
 * The files start with "<?php exit; ?>" so a web request for one of them prints nothing.
 *
 * Without WordPress (unit tests) set NOVA_TEST_OC_DIR to the store directory first.
 */

declare(strict_types=1);

if (!defined('ABSPATH') && !defined('NOVA_TEST_OC_DIR')) {
    exit();
}

if (!defined('NOVA_TEST_OC_DIR')) {
    define('NOVA_TEST_OC_DIR', (defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : sys_get_temp_dir()) . '/cache/nova-test-oc');
}

if (!class_exists('WP_Object_Cache', false)) {
    final class WP_Object_Cache
    {
        private const HEAD = "<?php exit; ?>\n";

        /** @var array<string, array<string, mixed>> group => key => value, this request only */
        private array $cache = [];

        /** @var array<string, true> */
        private array $global_groups = [];

        /** @var array<string, true> */
        private array $non_persistent_groups = [];

        private string $blog_prefix = '';

        private bool $multisite = false;

        public int $cache_hits = 0;

        public int $cache_misses = 0;

        public function __construct(private string $dir)
        {
            $this->multisite   = function_exists('is_multisite') && is_multisite();
            $this->blog_prefix = $this->multisite && function_exists('get_current_blog_id') ? get_current_blog_id() . ':' : '';
            if (PHP_SAPI !== 'cli') {
                // The integration checks look for this marker: proof that the web server
                // loaded the drop-in and can write to the shared store.
                $this->ensure_dir($this->dir);
                @touch($this->dir . '/web-seen');
            }
        }

        public function add($key, $data, string $group = 'default', int $expire = 0): bool
        {
            if (function_exists('wp_suspend_cache_addition') && wp_suspend_cache_addition()) {
                return false;
            }
            $found = false;
            $this->get($key, $group, false, $found);
            if ($found) {
                return false;
            }

            return $this->set($key, $data, $group, $expire);
        }

        public function replace($key, $data, string $group = 'default', int $expire = 0): bool
        {
            $found = false;
            $this->get($key, $group, false, $found);
            if (!$found) {
                return false;
            }

            return $this->set($key, $data, $group, $expire);
        }

        public function set($key, $data, string $group = 'default', int $expire = 0): bool
        {
            if (!$this->valid_key($key)) {
                return false;
            }
            $group = $this->group($group);
            $id    = $this->id($key, $group);
            if (is_object($data)) {
                $data = clone $data;
            }
            $this->cache[$group][$id] = $data;
            if ($this->is_persistent($group)) {
                $this->write($group, $id, $data, $expire);
            }

            return true;
        }

        /** @return mixed|false */
        public function get($key, string $group = 'default', bool $force = false, &$found = null)
        {
            $found = false;
            if (!$this->valid_key($key)) {
                return false;
            }
            $group = $this->group($group);
            $id    = $this->id($key, $group);
            if (!$force && isset($this->cache[$group]) && array_key_exists($id, $this->cache[$group])) {
                $found = true;
                $this->cache_hits++;
                $value = $this->cache[$group][$id];

                return is_object($value) ? clone $value : $value;
            }
            if ($this->is_persistent($group)) {
                $hit = false;
                $value = $this->read($group, $id, $hit);
                if ($hit) {
                    $this->cache[$group][$id] = $value;
                    $found = true;
                    $this->cache_hits++;

                    return is_object($value) ? clone $value : $value;
                }
            }
            $this->cache_misses++;

            return false;
        }

        public function delete($key, string $group = 'default'): bool
        {
            if (!$this->valid_key($key)) {
                return false;
            }
            $group = $this->group($group);
            $id    = $this->id($key, $group);
            $had   = isset($this->cache[$group]) && array_key_exists($id, $this->cache[$group]);
            unset($this->cache[$group][$id]);
            if ($this->is_persistent($group)) {
                $file = $this->file($group, $id);
                if (is_file($file)) {
                    $had = @unlink($file) || $had;
                }
            }

            return $had;
        }

        /** @return int|false */
        public function incr($key, int $offset = 1, string $group = 'default')
        {
            $found = false;
            $value = $this->get($key, $group, false, $found);
            if (!$found) {
                return false;
            }
            $value = is_numeric($value) ? (int) $value + $offset : $offset;
            $value = max(0, $value);
            $this->set($key, $value, $group);

            return $value;
        }

        /** @return int|false */
        public function decr($key, int $offset = 1, string $group = 'default')
        {
            return $this->incr($key, -$offset, $group);
        }

        public function flush(): bool
        {
            $this->cache = [];
            $this->remove_tree($this->dir, false);

            return true;
        }

        public function flush_runtime(): bool
        {
            $this->cache = [];

            return true;
        }

        public function flush_group(string $group): bool
        {
            $group = $this->group($group);
            unset($this->cache[$group]);
            $this->remove_tree($this->dir . '/' . md5($group), true);

            return true;
        }

        /** @param string|string[] $groups */
        public function add_global_groups($groups): void
        {
            foreach ((array) $groups as $group) {
                $this->global_groups[(string) $group] = true;
            }
        }

        /** @param string|string[] $groups */
        public function add_non_persistent_groups($groups): void
        {
            foreach ((array) $groups as $group) {
                $this->non_persistent_groups[(string) $group] = true;
            }
        }

        public function switch_to_blog(int $blog_id): void
        {
            $this->blog_prefix = $this->multisite ? $blog_id . ':' : '';
        }

        public function is_persistent(string $group): bool
        {
            return !isset($this->non_persistent_groups[$this->group($group)]);
        }

        private function group(string $group): string
        {
            return $group === '' ? 'default' : $group;
        }

        private function id($key, string $group): string
        {
            $key = (string) $key;

            return isset($this->global_groups[$group]) ? $key : $this->blog_prefix . $key;
        }

        private function valid_key($key): bool
        {
            return is_int($key) || (is_string($key) && trim($key) !== '');
        }

        private function file(string $group, string $id): string
        {
            return $this->dir . '/' . md5($group) . '/' . md5($id) . '.php';
        }

        private function write(string $group, string $id, $data, int $expire): void
        {
            $file = $this->file($group, $id);
            if (!$this->ensure_dir(dirname($file))) {
                return;
            }
            $until = $expire > 0 ? time() + $expire : 0;
            $tmp   = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (@file_put_contents($tmp, self::HEAD . serialize([$until, $data])) === false) {
                return;
            }
            @chmod($tmp, 0666);
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
            }
        }

        /** @return mixed */
        private function read(string $group, string $id, bool &$hit)
        {
            $hit  = false;
            $file = $this->file($group, $id);
            if (!is_file($file)) {
                return false;
            }
            $raw = @file_get_contents($file);
            if (!is_string($raw) || strncmp($raw, self::HEAD, strlen(self::HEAD)) !== 0) {
                return false;
            }
            $entry = @unserialize(substr($raw, strlen(self::HEAD)));
            if (!is_array($entry) || count($entry) !== 2) {
                return false;
            }
            [$until, $data] = $entry;
            if ($until > 0 && $until <= time()) {
                @unlink($file);

                return false;
            }
            $hit = true;

            return $data;
        }

        private function ensure_dir(string $dir): bool
        {
            if (is_dir($dir)) {
                return true;
            }
            $old = umask(0);
            $ok  = @mkdir($dir, 0777, true) || is_dir($dir);
            umask($old);

            return $ok;
        }

        private function remove_tree(string $dir, bool $self): void
        {
            if (!is_dir($dir)) {
                return;
            }
            foreach ((array) scandir($dir) as $name) {
                if ($name === '.' || $name === '..' || !is_string($name)) {
                    continue;
                }
                $path = $dir . '/' . $name;
                if (is_dir($path) && !is_link($path)) {
                    $this->remove_tree($path, true);
                } else {
                    @unlink($path);
                }
            }
            if ($self) {
                @rmdir($dir);
            }
        }
    }
}

function wp_cache_init(): void
{
    $GLOBALS['wp_object_cache'] = new WP_Object_Cache(NOVA_TEST_OC_DIR);
}

function wp_cache_add($key, $data, $group = '', $expire = 0): bool
{
    return $GLOBALS['wp_object_cache']->add($key, $data, (string) $group, (int) $expire);
}

function wp_cache_add_multiple(array $data, $group = '', $expire = 0): array
{
    $out = [];
    foreach ($data as $key => $value) {
        $out[$key] = wp_cache_add($key, $value, $group, $expire);
    }

    return $out;
}

function wp_cache_replace($key, $data, $group = '', $expire = 0): bool
{
    return $GLOBALS['wp_object_cache']->replace($key, $data, (string) $group, (int) $expire);
}

function wp_cache_set($key, $data, $group = '', $expire = 0): bool
{
    return $GLOBALS['wp_object_cache']->set($key, $data, (string) $group, (int) $expire);
}

function wp_cache_set_multiple(array $data, $group = '', $expire = 0): array
{
    $out = [];
    foreach ($data as $key => $value) {
        $out[$key] = wp_cache_set($key, $value, $group, $expire);
    }

    return $out;
}

function wp_cache_get($key, $group = '', $force = false, &$found = null)
{
    return $GLOBALS['wp_object_cache']->get($key, (string) $group, (bool) $force, $found);
}

function wp_cache_get_multiple($keys, $group = '', $force = false): array
{
    $out = [];
    foreach ((array) $keys as $key) {
        $out[$key] = wp_cache_get($key, $group, $force);
    }

    return $out;
}

function wp_cache_delete($key, $group = ''): bool
{
    return $GLOBALS['wp_object_cache']->delete($key, (string) $group);
}

function wp_cache_delete_multiple(array $keys, $group = ''): array
{
    $out = [];
    foreach ($keys as $key) {
        $out[$key] = wp_cache_delete($key, $group);
    }

    return $out;
}

function wp_cache_incr($key, $offset = 1, $group = '')
{
    return $GLOBALS['wp_object_cache']->incr($key, (int) $offset, (string) $group);
}

function wp_cache_decr($key, $offset = 1, $group = '')
{
    return $GLOBALS['wp_object_cache']->decr($key, (int) $offset, (string) $group);
}

function wp_cache_flush(): bool
{
    return $GLOBALS['wp_object_cache']->flush();
}

function wp_cache_flush_runtime(): bool
{
    return $GLOBALS['wp_object_cache']->flush_runtime();
}

function wp_cache_flush_group($group): bool
{
    return $GLOBALS['wp_object_cache']->flush_group((string) $group);
}

function wp_cache_supports($feature): bool
{
    return in_array($feature, ['add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group'], true);
}

function wp_cache_close(): bool
{
    return true;
}

function wp_cache_add_global_groups($groups): void
{
    $GLOBALS['wp_object_cache']->add_global_groups($groups);
}

function wp_cache_add_non_persistent_groups($groups): void
{
    $GLOBALS['wp_object_cache']->add_non_persistent_groups($groups);
}

function wp_cache_switch_to_blog($blog_id): void
{
    $GLOBALS['wp_object_cache']->switch_to_blog((int) $blog_id);
}

function wp_cache_reset(): void
{
    $GLOBALS['wp_object_cache']->flush_runtime();
}

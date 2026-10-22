<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Doc rows: each claim must stay true against the code, and the old,
 * wrong wording must not come back.
 */
final class Sr1015V2DocsTest extends TestCase
{
    /** File text with every run of whitespace turned into one space, so line breaks do not matter. */
    private static function text(string $file): string
    {
        $path = dirname(__DIR__, 2) . '/' . $file;
        self::assertFileExists($path);

        return (string) preg_replace('/\s+/', ' ', (string) file_get_contents($path));
    }

    /** sr1015-t2-02-02: with no key the gate is inactive, so "the switch stays off" needs its condition. */
    public function testSr1015T20202SwitchOffClaimIsConditional(): void
    {
        $readme = str_replace('**', '', self::text('readme.txt'));
        self::assertStringContainsString('* Once a key is added, the real database switch stays off.', $readme);
        self::assertStringNotContainsString('* The real database switch stays off.', $readme);
    }

    /** v1-N1: a wrong try that waits too long for the tries lock is not counted (includes/hooks.php "Busy: do not count"). */
    public function testV1N1UncountedBusyTryIsDocumented(): void
    {
        foreach (['readme.txt', 'README.md'] as $file) {
            $text = self::text($file);
            self::assertStringContainsString('A wrong key that waits more than 5 seconds for the tries lock is not counted.', $text, $file);
            self::assertStringContainsString('can go past the limit of 10', $text, $file);
            self::assertStringContainsString('A wrong key still never opens the gate, and a blocked address stays blocked.', $text, $file);
        }
    }

    /** fx-30: the suite now runs with a test-only persistent object cache drop-in. */
    public function testL2PersistentCacheLimitIsTruthful(): void
    {
        $readme = self::text('README.md');
        self::assertStringNotContainsString('No test runs with a persistent object cache.', $readme);
        self::assertStringContainsString('a test-only file cache drop-in, not Redis or Memcached', $readme);
    }

    /** fx-12: a plugin that changes the REST prefix after Nova Gate loads is named in Limits. */
    public function testFx12LateRestPrefixIsDocumented(): void
    {
        foreach (['readme.txt', 'README.md'] as $file) {
            $text = self::text($file);
            self::assertStringContainsString('A plugin that changes the REST prefix should load before Nova Gate.', $text, $file);
            self::assertStringContainsString('checks the one-time link route again at `init` and at `parse_request`', $text, $file);
        }
    }

    /**
     * v2-c1: self_heal() returns early while the gate is inactive, so a stale cached
     * switch can survive a change that skips Nova Gate's own key removal. Say so, and say what to do.
     */
    public function testV2C1StaleCacheWhenInactiveIsDocumented(): void
    {
        $sentence = 'With a persistent object cache, a cached switch "on" can stay behind when the gate becomes'
            . ' inactive without Nova Gate\'s own key removal. Examples: you remove `NOVA_GATE_KEY_HASH` from'
            . ' `wp-config.php`, or you delete the key options in the database directly. Self-heal does not run'
            . ' while the gate is inactive. Flush the object cache after such a change.';
        foreach (['readme.txt', 'README.md'] as $file) {
            self::assertStringContainsString($sentence, self::text($file), $file);
        }
        // The claim rests on this line: self_heal() does nothing while the gate is inactive.
        $hooks = self::text('includes/hooks.php');
        self::assertStringContainsString('function self_heal(): void { if (!is_active()) { return; }', $hooks);
    }

    /** sr1015-t2-02-06: the "only writes" comment names every caller of force_switch_off(). */
    public function testFx28OnlyWritesCommentNamesEveryCaller(): void
    {
        $hooks = self::text('includes/hooks.php');
        self::assertMatchesRegularExpression(
            '~only writes Nova Gate makes to Novamira\'s options:[^/]*add_key\(\)[^/]*self_heal\(\)[^/]*heal_added_switch\(\)[^/]*\*/ function force_switch_off\(\)~',
            $hooks
        );
    }
}

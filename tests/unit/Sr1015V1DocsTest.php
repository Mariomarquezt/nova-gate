<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Doc and config rows of the 2026-10-15 review (fx-24 to fx-29): the corrected claims
 * must stay in the docs, the wrong ones must not come back, and the wp-env plugin folder
 * must not depend on the clone folder name.
 */
final class Sr1015V1DocsTest extends TestCase
{
    /** File text with every run of whitespace turned into one space, so line breaks do not matter. */
    private static function text(string $file): string
    {
        $path = dirname(__DIR__, 2) . '/' . $file;
        self::assertFileExists($path);

        return (string) preg_replace('/\s+/', ' ', (string) file_get_contents($path));
    }

    /** fx-25 / sr1015-t2-02-10: the plugin is mounted as nova-gate whatever the checkout folder is called. */
    public function testFx25WpEnvMapsThePluginFolderByName(): void
    {
        $config = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/.wp-env.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('.', $config['mappings']['wp-content/plugins/nova-gate'] ?? null);
        self::assertNotContains('.', $config['plugins'] ?? [], 'A "." plugin entry is mounted under the clone folder name.');
    }

    /** fx-24 / sr1015-t2-02-09, t4-03-16: the runtime floor and the test-tool floor are both stated. */
    public function testFx24PhpFloorsAreDocumented(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('>=8.0', $composer['require']['php'] ?? null);
        self::assertStringContainsString('The test tools (PHPUnit 11.5) need PHP 8.2+.', self::text('README.md'));
    }

    /** fx-26 / sr1015-t2-02-02: "the switch is off after removal" only holds when a key was set. */
    public function testFx26RemovalClaimIsConditional(): void
    {
        $readme = self::text('readme.txt');
        self::assertStringContainsString('If a key was set while Nova Gate was active, the database switch is off', $readme);
        self::assertStringContainsString('If no key was ever set, Nova Gate never touched Novamira\'s options', $readme);
        self::assertStringNotContainsString('The database switch is already off', $readme);
        self::assertStringContainsString('If no key was ever set, Nova Gate never touched Novamira\'s options', self::text('README.md'));
    }

    /** fx-27 / sr1015-t2-02-03: a manual open lets every authenticated caller in, and the docs say so. */
    public function testFx27ManualOpenAdmitsEveryCaller(): void
    {
        foreach (['readme.txt', 'README.md'] as $file) {
            $text = str_replace('**', '', self::text($file));
            self::assertStringContainsString('every authenticated caller gets in', $text, $file);
            self::assertStringNotContainsString('one request at a time', $text, $file);
        }
    }

    /** fx-27 / sr1015-t2-02-03: the plugin header and composer.json also name the timed manual open. */
    public function testFx27PluginAndComposerDescriptionsNameTheManualOpen(): void
    {
        preg_match('/^ \* Description: (.*)$/m', (string) file_get_contents(dirname(__DIR__, 2) . '/nova-gate.php'), $header);
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['nova-gate.php' => $header[1] ?? '', 'composer.json' => (string) ($composer['description'] ?? '')] as $file => $description) {
            self::assertStringContainsString('off for everyone', $description, $file);
            self::assertStringContainsString('opens them for a request that carries a right', $description, $file);
            self::assertStringContainsString('An admin can also open them for a set time.', $description, $file);
            self::assertStringNotContainsString('one request at a time', $description, $file);
        }
        self::assertStringContainsString('Independent add-on, not made by Novamira.', $header[1] ?? '');
    }

    /** fx-28 / sr1015-t2-02-06: the first key also deletes Novamira's domain option. */
    public function testFx28DomainDeletionIsDocumented(): void
    {
        self::assertStringContainsString('it sets the switch off and deletes the domain option', self::text('readme.txt'));
        self::assertStringContainsString('deletes Novamira\'s domain option (`novamira_ai_abilities_domain`)', self::text('README.md'));
        self::assertStringNotContainsString('writes to them only to set the switch off', self::text('readme.txt'));
    }

    /** fx-28 / sr1015-t2-02-06: self-heal writes again, so no doc may say the write happens once. */
    public function testFx28SelfHealWriteIsDocumented(): void
    {
        foreach (['readme.txt', 'README.md'] as $file) {
            $text = self::text($file);
            self::assertStringNotContainsString('writes once', $text, $file);
            self::assertStringNotContainsString('to the database once', $text, $file);
            self::assertStringContainsString('again whenever it finds the switch on while the gate is active', $text, $file);
        }
        $hooks = self::text('includes/hooks.php');
        self::assertStringNotContainsString('The only write Nova Gate ever makes', $hooks);
    }

    /** fx-29 / fx-22: the docs say that other plugins' routes are not gated on an early boot. */
    public function testFx29OtherPluginsRoutesAreNamed(): void
    {
        foreach (['readme.txt', 'README.md'] as $file) {
            $text = self::text($file);
            self::assertStringContainsString('Other plugins\' routes retain their own authentication and permission checks.', $text, $file);
            self::assertStringContainsString('/mcp/mcp-adapter-default-server', $text, $file);
        }
    }
}

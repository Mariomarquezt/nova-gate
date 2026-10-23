<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * B1-7: without an "Update URI" header, WordPress can match this plugin to a wordpress.org
 * plugin with the slug "nova-gate" and offer that plugin as an update. The header must be
 * present in the main plugin file header and point at the GitHub repo.
 */
final class UpdateUriHeaderTest extends TestCase
{
    public function testMainFileHeaderHasUpdateUri(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/nova-gate.php');
        $header = substr($source, 0, (int) strpos($source, '*/'));

        self::assertSame(
            1,
            preg_match('/^[ \t\/*#@]*Update URI:(.*)$/mi', $header, $match),
            'nova-gate.php header has no Update URI line'
        );
        self::assertSame('https://github.com/Mariomarquezt/nova-gate', trim($match[1]));
    }
}

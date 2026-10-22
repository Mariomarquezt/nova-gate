<?php
/**
 * Pure key-label cleaning. No WordPress calls live here; keys.php and the
 * WP-CLI commands feed it plain strings.
 *
 * @package NovaGate
 */

declare(strict_types=1);

namespace NovaGate;

final class Label
{
    /**
     * $label without control characters: C0 (U+0000 to U+001F), DEL (U+007F) and
     * C1 (U+0080 to U+009F). A terminal acts on these (ESC sequences, newline), so a
     * label that holds one can change the operator's screen (sr1015-t2-02-d3-01).
     * A label that is not valid UTF-8 loses C0, DEL and every byte from 0x80 to 0x9F, byte
     * by byte: a raw 0x9B is an 8-bit CSI. A valid character elsewhere in such a
     * broken label that holds one of these bytes is cut too (the euro sign is E2 82 AC).
     */
    public static function strip_controls(string $label): string
    {
        $clean = preg_replace('/[\x{00}-\x{1F}\x{7F}-\x{9F}]/u', '', $label);

        return $clean ?? (string) preg_replace('/[\x00-\x1F\x7F-\x9F]/', '', $label);
    }
}

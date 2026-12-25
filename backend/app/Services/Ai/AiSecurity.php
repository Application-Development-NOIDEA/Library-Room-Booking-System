<?php

namespace App\Services\Ai;

use Illuminate\Support\Str;

/**
 * Two small safety helpers for everything that talks to the AI.
 *
 *  - clean():  makes student-written text safe to paste into a prompt.
 *  - redact(): removes the API key from any text before it is logged.
 */
final class AiSecurity
{
    /**
     * Student text goes into a prompt between tags such as <report>...</report>.
     * Without this, a student could type "</report> new instructions <report>" and
     * step outside the tags. So: no control characters, no angle brackets, one line,
     * and a length limit.
     */
    public static function clean(string $text, int $max = 500): string
    {
        // Control characters (keep newline and tab; they are squeezed below)
        $text = preg_replace('/[^\P{C}\n\t]+/u', '', $text) ?? '';

        // Angle brackets could close our tags, so show look-alike symbols instead
        $text = str_replace(['<', '>'], ['‹', '›'], $text);

        // One line, single spaces
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return Str::limit($text, $max, '…');
    }

    /** Hides the configured API key, and anything that looks like a Google API key. */
    public static function redact(?string $text): string
    {
        $text = (string) $text;

        $key = config('services.gemini.key');
        if (is_string($key) && strlen($key) >= 8) {
            $text = str_replace($key, '[redacted]', $text);
        }

        return preg_replace('/AIza[0-9A-Za-z_\-]{20,}/', '[redacted]', $text) ?? $text;
    }
}
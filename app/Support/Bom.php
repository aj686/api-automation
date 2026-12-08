<?php

namespace App\Support;

/**
 * Exports saved by older Postman apps and by Windows editors (Notepad) start
 * with a UTF-8 byte order mark, which json_decode() refuses; newman and the
 * Postman CLI accept such files, so the importers do too.
 */
final class Bom
{
    public static function strip(string $text): string
    {
        return str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
    }
}

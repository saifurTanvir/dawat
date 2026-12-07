<?php

namespace App\Filament\Support;

use Illuminate\Support\HtmlString;

/**
 * Owner, 7 Dec: when something is locked, the reason or the time it opens is shown in
 * red, so nobody misses it — in the admin as in the apps (`.locked-note` there).
 */
final class LockedNote
{
    public static function make(string $text): HtmlString
    {
        return new HtmlString('<span style="color: var(--danger-600, #b8322a); font-weight: 600">'.e($text).'</span>');
    }
}

<?php

namespace App\Filament\Support;

/** Brand assets shared by the admin and shop panels. */
final class Branding
{
    /**
     * Favicon URL carrying a hash of the file, e.g. /favicon.ico?v=1a2b3c4d.
     *
     * Hostinger's CDN and browsers cache favicon.ico for days, so a changed icon kept showing the
     * old one. A new file gives a new URL, which no cache has seen.
     */
    public static function faviconUrl(): string
    {
        $path = public_path('favicon.ico');
        $version = is_file($path) ? substr((string) md5_file($path), 0, 8) : '0';

        return asset('favicon.ico').'?v='.$version;
    }
}

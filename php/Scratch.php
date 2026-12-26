<?php

declare(strict_types=1);

namespace Versions;

/** Files that lie on the panel for a moment. A worker that is killed cannot take its own away, so the next one does. */
final class Scratch
{
    /** Nothing here is at work with one file for longer. */
    private const int OLD = 3600;

    public static function make(): string
    {
        foreach (glob(sys_get_temp_dir().'/versions*') ?: [] as $path) {
            if (is_file($path) && time() - (int) @filemtime($path) > self::OLD) {
                self::drop($path);
            }
        }

        return (string) tempnam(sys_get_temp_dir(), 'versions');
    }

    /** Only what make() has made. */
    public static function drop(?string $path): void
    {
        // How many signs tempnam() adds differs from PHP to PHP: six, or nineteen in the panel's own.
        if ($path !== null && dirname($path) === rtrim(sys_get_temp_dir(), '/') && preg_match('/^versions[A-Za-z0-9]{6,}$/D', basename($path)) === 1 && is_file($path) && ! is_link($path)) {
            @unlink($path);
        }
    }
}

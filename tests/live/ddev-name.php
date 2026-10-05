<?php

declare(strict_types=1);

/**
 * Pfad eines nach der Instanz benannten Verweises auf ddev (/tmp/acli-bin/ddev-<instanz>), damit Prozesse in der
 * Prozessliste zuordenbar sind (Entscheidung 05.10.2026). Rückfall: ddev aus PATH.
 */
function acli_ddev(string $dir): string
{
    $real = (new Symfony\Component\Process\ExecutableFinder())->find('ddev');

    if (null === $real) {
        return 'ddev';
    }

    $link = '/tmp/acli-bin/ddev-'.basename($dir);

    if (!is_link($link) || readlink($link) !== $real) {
        @mkdir(\dirname($link), 0o755, true);
        @unlink($link);
        @symlink($real, $link);
    }

    return is_link($link) ? $link : $real;
}

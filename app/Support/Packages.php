<?php

namespace App\Support;

/**
 * Die Logic-Projekte in einem Ordner.
 */
class Packages
{
    /**
     * Alle .logicx-Pakete unterhalb eines Verzeichnisses, ohne hineinzusteigen.
     *
     * @return array<int, string>
     */
    public static function in(string $dir): array
    {
        $out = [];

        foreach (@scandir($dir) ?: [] as $entry) {
            if (str_starts_with($entry, '.')) {
                continue;
            }

            $path = $dir.'/'.$entry;

            if (! is_dir($path)) {
                continue;
            }

            if (str_ends_with($entry, '.logicx')) {
                $out[] = $path;

                continue;
            }

            $out = array_merge($out, self::in($path));
        }

        return $out;
    }
}

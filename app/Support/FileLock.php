<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\File;

/**
 * Lässt immer nur einen Prozess an etwas heran. Stirbt er, gibt macOS die
 * Sperre von selbst frei.
 */
class FileLock
{
    /** @var array<string, true> */
    private static array $held = [];

    /**
     * Wartet, bis die Sperre frei ist. Verschachtelte Aufrufe sind erlaubt.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function wait(string $path, Closure $work): mixed
    {
        return self::hold($path, $work, LOCK_EX);
    }

    /**
     * Tut nichts, wenn die Sperre schon jemand hat.
     */
    public static function try(string $path, Closure $work): void
    {
        self::hold($path, $work, LOCK_EX | LOCK_NB);
    }

    private static function hold(string $path, Closure $work, int $mode): mixed
    {
        if (isset(self::$held[$path])) {
            return $work();
        }

        File::ensureDirectoryExists(dirname($path));
        $handle = fopen($path, 'c');

        if ($handle === false || ! flock($handle, $mode)) {
            return null;
        }

        self::$held[$path] = true;

        try {
            return $work();
        } finally {
            unset(self::$held[$path]);
            fclose($handle);
        }
    }
}

<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;

/**
 * Das Mac-Programm, in dem dieses PHP läuft.
 */
class AppProcess
{
    public function id(): ?int
    {
        preg_match_all('~^\s*(\d+)\s+(\d+)\s+(.+?)\s*$~m', Process::timeout(10)->run(['/bin/ps', '-axo', 'pid=,ppid=,comm='])->output(), $rows, PREG_SET_ORDER);
        $processes = array_column($rows, null, 1);

        for ($pid = (string) getmypid(); isset($processes[$pid]); $pid = $processes[$pid][2]) {
            if (preg_match('~\.app/Contents/MacOS/[^/]+$~', $processes[$pid][3]) === 1) {
                return (int) $pid;
            }
        }

        return null;
    }

    /**
     * Wo das Programm liegt, oder null, wenn es nicht gebaut ist.
     */
    public function path(): ?string
    {
        return preg_match('~^(.+?\.app)/Contents/Resources/~', base_path().'/', $match) === 1 ? $match[1] : null;
    }

    /**
     * Startet ein Skript, das weiterläuft, wenn Tonregal beendet wird.
     */
    public function detach(string $script, string ...$arguments): void
    {
        Process::timeout(10)->run(['/bin/sh', '-c', 'nohup /bin/sh "$@" </dev/null >/dev/null 2>&1 &', 'tonregal', resource_path($script), ...$arguments]);
    }
}

<?php

namespace App\Console\Commands;

use App\Support\BounceQueue;
use App\Support\FileLock;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

class WorkBounces extends Command
{
    protected $signature = 'bounces:work';

    protected $description = 'Arbeitet die Warteschlange der Bounces ab, bis sie leer ist oder anhält';

    private ?InvokedProcess $awake = null;

    public function handle(BounceQueue $queue): int
    {
        FileLock::try(storage_path('app/bounce/arbeiter.lock'), function () use ($queue): void {
            while ($queue->isActive()) {
                $queue->step();
                $this->keepAwake($queue->isActive() && $queue->state()['waiting'] === null);
                Sleep::for(2)->seconds();
            }

            $this->keepAwake(false);
        });

        return self::SUCCESS;
    }

    /**
     * Ginge der Bildschirm aus, sperrte sich der Mac, und Logic ließe sich
     * nicht mehr bedienen. Endet dieser Prozess, endet auch caffeinate.
     */
    private function keepAwake(bool $isNeeded): void
    {
        if ($isNeeded && $this->awake === null) {
            $this->awake = Process::forever()->start(['/usr/bin/caffeinate', '-d', '-i', '-w', (string) getmypid()]);
        } elseif (! $isNeeded && $this->awake !== null) {
            $this->awake->signal(SIGTERM);
            $this->awake = null;
        }
    }
}

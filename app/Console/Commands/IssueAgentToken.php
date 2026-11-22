<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class IssueAgentToken extends Command
{
    protected $signature = 'archive:token {name : Name des Benutzers, zu dem der Rechner gehört}';

    protected $description = 'Erzeugt ein neues Token für den Agenten eines Rechners';

    public function handle(): int
    {
        $user = User::where('name', $this->argument('name'))->first();

        if ($user === null) {
            $this->error('Kein Benutzer namens '.$this->argument('name').'.');
            $this->line('Vorhanden: '.User::pluck('name')->implode(', '));

            return self::FAILURE;
        }

        $token = Str::random(48);
        $user->forceFill(['agent_token' => $token])->save();

        $this->info('Token für '.$user->name.':');
        $this->line($token);
        $this->newLine();
        $this->comment('In bin/logicarchive-agent.sh bei TOKEN eintragen.');
        $this->comment('Ein neues Token macht das alte dieses Benutzers ungültig.');

        return self::SUCCESS;
    }
}

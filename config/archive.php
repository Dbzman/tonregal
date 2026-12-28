<?php

return [

    /*
    | Wurzel des Logic-Archivs. Der Scanner liest hier nur, solange
    | write_ids false ist.
    */
    'root' => env('ARCHIVE_ROOT', ''),

    /*
    | Ordner mit fertigen Bounces, relativ zur Wurzel. Dateien darin
    | werden über ihren Namen einem Projekt zugeordnet.
    */
    'bounces' => env('ARCHIVE_BOUNCES', 'Bounces'),

    /*
    | Hilfsprogramm, das Logic für einen Bounce bedient. Ohne Angabe das
    | mitgelieferte aus resources, siehe mac/bounce-bauen.sh.
    */
    'bounce_helper' => env('ARCHIVE_BOUNCE_HELPER'),

    /*
    | Legt beim Scan eine ID-Datei im Projektpaket an, damit ein Projekt
    | nach dem Verschieben oder Umbenennen wiedererkannt wird.
    */
    'write_ids' => (bool) env('ARCHIVE_WRITE_IDS', false),

    /*
    | Anmeldung per Benutzerauswahl statt Passwort. Nur vertretbar, solange
    | die App ausschließlich im eigenen Netz erreichbar ist (WireGuard).
    | Sobald sie von außen erreichbar wäre: auf false setzen.
    */
    'simple_login' => (bool) env('ARCHIVE_SIMPLE_LOGIN', false),

    /*
    | Notbremse gegen einen falsch gesetzten ARCHIVE_ROOT. Würde ein Lauf mehr
    | als diesen Anteil des bekannten Bestands als verschwunden markieren,
    | bricht er lieber ab. Typischer Fall: Die Wurzel zeigt auf einen Ordner,
    | der noch synchronisiert wird — dann ist "fast alles weg" keine Tatsache,
    | sondern ein Messfehler. Mit --force trotzdem durchziehen.
    |
    | Greift erst ab 'missing_guard_min' bekannten Projekten, damit ein kleines
    | oder frisches Archiv nicht ausgebremst wird. 0 schaltet die Bremse ab.
    */
    'missing_guard' => (float) env('ARCHIVE_MISSING_GUARD', 0.5),
    'missing_guard_min' => (int) env('ARCHIVE_MISSING_GUARD_MIN', 20),

    /*
    | Nach so vielen Stunden gilt eine Sperre als vergessen und wird beim
    | nächsten Scan freigegeben. 0 schaltet das ab.
    */
    'work_lock_hours' => (int) env('ARCHIVE_WORK_LOCK_HOURS', 14),

    /*
    | Einstufung nach Reifegrad. Geprüft wird von oben nach unten, die erste
    | zutreffende Regel gewinnt; greift keine, bleibt es bei 'schnipsel'.
    | 'tracks' sind Spuren, 'audio' die Zahl der Aufnahmen im Projekt.
    | Das sind Schätzwerte, keine Wahrheit — dreh daran, wenn die Einstufung
    | für dein Archiv danebenliegt, und lass danach archive:scan laufen.
    */
    'categories' => [
        // Reines Herumprobieren: keine einzige Aufnahme, wenige Spuren.
        ['name' => 'skizze', 'audio_max' => 0, 'tracks_max' => 12],

        // Ein Einfall: wenige Spuren und kaum Aufnahmen.
        ['name' => 'schnipsel', 'tracks_max' => 8, 'audio_max' => 4],

        // Richtig weit: viele Spuren und viel eingespielt.
        ['name' => 'ausgebaut', 'tracks_min' => 25, 'audio_min' => 20],

        // Angefangen: entweder viele Spuren oder einiges aufgenommen.
        ['name' => 'angefangen', 'any' => true, 'tracks_min' => 15, 'audio_min' => 10],
    ],

    'category_default' => 'schnipsel',

    /*
    | Wo das eigenständige Programm nach neuen Versionen fragt. Das geht nur,
    | solange das Repository öffentlich ist.
    */
    'updates' => env('TONREGAL_UPDATES', 'https://api.github.com/repos/Dbzman/tonregal/releases/latest'),

    /*
    | Breite der abgelegten Fensterbilder in Pixeln.
    */
    'shot_width' => (int) env('ARCHIVE_SHOT_WIDTH', 900),

    /*
    | Breite der kleinen Vorschau im Kachelraster.
    */
    'thumb_width' => (int) env('ARCHIVE_THUMB_WIDTH', 420),

];

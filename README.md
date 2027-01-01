<p align="center"><img src="public/logo.svg" width="112" height="112" alt="Logo von Tonregal"></p>

<h1 align="center">Tonregal</h1>

<p align="center">Ordnung in Logic-Pro-Projekten, allein oder zu zweit.</p>

## Warum es das gibt

Bei mir haben sich über die Jahre sehr viele Logic-Projekte angesammelt: angefangene Songs, Schnipsel, Kopien von Kopien, fertige Stücke. Im Finder sehen sie alle gleich aus. Ich wusste nicht mehr, was wovon die richtige Fassung ist, woran ich zuletzt saß und was eigentlich weg kann.

Dazu kam, dass ich die Projekte mit einem Freund teile. Öffnen zwei Leute dasselbe Projekt und sichern beide, gibt es zwei Fassungen, und im schlimmsten Fall geht Arbeit verloren.

Tonregal ist meine Lösung dafür. Ich habe es für mich gebaut, aber vielleicht hilft es dir auch.

## Was es kann

- **Übersicht mit Bildern:** Jedes Projekt erscheint mit seinem Logic-Fenster als Vorschau, dazu Spuren, Größe und Datum.
- **Ein Status je Projekt:** aktuell, bouncen, fertig, Material, Archiv oder weg, dazu eine Notiz. Alles ohne Status ist noch offen.
- **Aufräumen per Taste:** ein Projekt nach dem anderen ansehen und entscheiden, oder verwandte Fassungen vergleichen.
- **Direkt in Logic öffnen:** ein Klick genügt.
- **Bounces erzeugen:** Tonregal lässt Logic eine Kopie des Projekts bouncen, schneidet die Stille am Ende ab und meldet fehlende Plug-ins. Beim ersten Mal fragt macOS dafür nach einer Freigabe unter „Bedienungshilfen“. Logic ist dabei ein paar Sekunden im Vordergrund.
- **Sehen, wer woran sitzt:** Hat jemand anderes das Projekt gerade offen, fragt Tonregal vorher nach.
- **Verträgt sich mit Syncthing:** Solange ein Projekt offen ist, pausiert der Abgleich dieses Ordners.
- **Kein Server nötig:** Die App läuft auf deinem Mac und sitzt nach dem Schließen in der Menüleiste.

Status, Notiz und Verlauf stehen in einer kleinen Datei im Projekt selbst (`Resources/.archive-id`). Sie wandern also mit, wenn du es verschiebst, umbenennst oder teilst. Die Datenbank ist nur ein Zwischenspeicher.

## Installieren

1. Lade unter [Releases](https://github.com/Dbzman/tonregal/releases) das passende DMG: `arm64` für Macs mit Apple-Chip, `x64` für Intel-Macs. Die Intel-Fassung ist bisher nicht auf einem echten Intel-Mac getestet.
2. Zieh Tonregal in den Ordner „Programme“ und öffne es.
3. macOS blockiert den ersten Start, weil die App keine Entwickler-Signatur von Apple hat. Gib sie in den Systemeinstellungen unter „Datenschutz & Sicherheit“ frei.
4. Trag deinen Namen ein und wähl den Ordner mit deinen Logic-Projekten.

Tonregal findet die Projekte auch in Unterordnern, die Sortierung ist dir überlassen. Nur `Bounces` direkt im gewählten Ordner hat eine feste Aufgabe:

```
Musik/              der gewählte Ordner
├── 2024/           deine Projekte, sortiert wie du magst
│   └── Lied.logicx
└── Bounces/        fertige Bounces, entsteht beim ersten Mal
    └── Lied.m4a    gehört über den Namen zum Projekt
```

Neue Versionen bietet Tonregal danach von selbst an. Dafür fragt es ab und zu bei GitHub nach und schickt dabei nichts über dich oder deine Projekte mit.

> [!IMPORTANT]
> Hab immer ein Backup deiner Projekte. Ein Abgleich mit Syncthing oder einer Cloud ist keins.

## Zu zweit benutzen

Die Projekte gleicht ihr selbst ab, zum Beispiel mit [Syncthing](https://syncthing.net). Für den Live-Status braucht ihr einen zweiten, kleinen gemeinsamen Ordner außerhalb der Projekte. Den wählt ihr in Tonregal unter „Einstellungen“ aus.

## Mit KI gebaut

Tonregal ist zusammen mit [Claude Code](https://claude.com/claude-code) entstanden. Den Code hat die KI geschrieben. Von mir kommen die Idee, die Entscheidungen und die Rückmeldungen aus dem Ausprobieren. Es gibt automatische Tests, aber keine Garantie: Benutzung auf eigene Gefahr.

## Entwickeln

Gebaut mit Laravel, Filament und NativePHP. Du brauchst einen Mac mit PHP 8.5, Composer und Node.

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan test --compact
./mac/app-bauen.sh
```

Die letzte Zeile baut die App nach `nativephp/electron/dist`, mit `x64` dahinter für Intel-Macs.

Ein Tag wie `v1.2.3` baut auf GitHub beide Fassungen und legt das Release an. Der Text des Tags steht später im Update-Fenster der App.

Tonregal läuft auch als Web-App, die ist aber nur für den eigenen Rechner oder das eigene Netz gedacht. Stell sie nicht ins Internet.

## Lizenz

[MIT](LICENSE): Du darfst den Code frei benutzen, ändern und weitergeben, solange der Lizenztext dabei bleibt.

---

Logic Pro ist eine Marke von Apple. Tonregal hat mit Apple nichts zu tun.

#!/bin/sh
# Lädt ein Update, prüft es, beendet Tonregal, tauscht das Programm aus und
# startet es wieder. Geht vorher etwas schief, läuft die alte Version weiter.
#
# Aufruf: update-einspielen.sh <Prozessnummer> <Programm> <Adresse> <SHA-256>
#                              <Version> <Bundle-ID> <Datei für den Stand>

pid="$1"; app="$2"; adresse="$3"; summe="$4"; version="$5"; kennung="$6"; stand="$7"

# Neben dem Programm, damit das Austauschen nur ein Umbenennen ist.
arbeit="$(mktemp -d "$(dirname "$app")/.tonregal-update.XXXXXX")" || {
    printf 'fehler: Tonregal darf in seinem Ordner nichts ändern.\n' > "$stand"
    exit 1
}
trap 'rm -rf "$arbeit"' EXIT

abbruch() {
    printf 'fehler: %s\n' "$1" > "$stand"
    exit 1
}

wert() {
    /usr/libexec/PlistBuddy -c "Print :$1" "$arbeit/neu/Tonregal.app/Contents/Info.plist" 2>/dev/null
}

/usr/bin/curl -fsSL --retry 2 --connect-timeout 20 --speed-limit 1000 --speed-time 60 -o "$arbeit/neu.zip" "$adresse" \
    || abbruch 'Das Update ließ sich nicht laden.'

[ "$(/usr/bin/shasum -a 256 "$arbeit/neu.zip" | cut -d' ' -f1)" = "$summe" ] \
    || abbruch 'Das geladene Update ist beschädigt.'

/usr/bin/ditto -xk "$arbeit/neu.zip" "$arbeit/neu" \
    && /usr/bin/codesign --verify --deep --strict "$arbeit/neu/Tonregal.app" 2>/dev/null \
    && [ "$(wert CFBundleIdentifier)" = "$kennung" ] \
    && [ "$(wert CFBundleShortVersionString)" = "$version" ] \
    || abbruch 'Das geladene Update passt nicht zu Tonregal.'

kill -TERM "$pid" 2>/dev/null
gewartet=0
while kill -0 "$pid" 2>/dev/null; do
    [ "$gewartet" -lt 60 ] || abbruch 'Tonregal ließ sich nicht beenden.'
    gewartet=$((gewartet + 1))
    sleep 1
done

if ! mv "$app" "$arbeit/alt.app"; then
    printf 'fehler: macOS hat das Austauschen verhindert.\n' > "$stand"
elif ! mv "$arbeit/neu/Tonregal.app" "$app"; then
    mv "$arbeit/alt.app" "$app"
    printf 'fehler: macOS hat das Austauschen verhindert.\n' > "$stand"
else
    rm -f "$stand"
fi

/usr/bin/open "$app"

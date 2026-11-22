#!/bin/bash
#
# Logic-Archiv Agent
#
#   ./logicarchive-agent.sh pair     einmalig: Rechner mit dem Archiv verbinden
#   ./logicarchive-agent.sh          melden, was Logic gerade offen hat
#   ./logicarchive-agent.sh status   zeigen, wie es um alles steht
#
# Beim Verbinden zeigt das Skript einen sechsstelligen Code und öffnet den
# Browser. Dort bestätigst du ihn, danach holt sich das Skript sein Token
# selbst ab und legt es in ~/.config/logicarchive/config ab.
#
# Es liest nur, welche Dateien der Logic-Prozess offen hat, und schreibt
# nichts in deine Projekte.

set -uo pipefail

CONFIG_DIR="$HOME/.config/logicarchive"
CONFIG="$CONFIG_DIR/config"

SERVER="${LOGICARCHIVE_SERVER:-http://logicarchive.test}"
ARCHIVE_ROOT="${LOGICARCHIVE_ROOT:-$HOME/Music/Logic}"
TOKEN="${LOGICARCHIVE_TOKEN:-}"

# Ordner-Id in Syncthing. Leer = Anhalten ist abgeschaltet.
SYNCTHING_FOLDER="${LOGICARCHIVE_SYNCTHING_FOLDER:-}"

[ -f "$CONFIG" ] && . "$CONFIG"

json_feld() {
    # $1 = JSON, $2 = Feldname
    printf '%s' "$1" | /usr/bin/python3 -I -c \
        'import json,sys;print(json.load(sys.stdin).get(sys.argv[1],""))' "$2" 2>/dev/null
}

verbinden() {
    local rechnername antwort pairing_id code url versuch status token

    rechnername="$(scutil --get ComputerName 2>/dev/null || hostname)"

    antwort="$(curl -sS -m 10 -X POST "$SERVER/api/pair/start" \
        -H 'Content-Type: application/json' -H 'Accept: application/json' \
        -d "{\"name\":\"$rechnername\",\"platform\":\"macos\"}")" || {
        echo "Server nicht erreichbar: $SERVER" >&2
        return 1
    }

    pairing_id="$(json_feld "$antwort" pairing_id)"
    code="$(json_feld "$antwort" code)"
    url="$(json_feld "$antwort" url)"

    if [ -z "$code" ]; then
        echo "Unerwartete Antwort: $antwort" >&2
        return 1
    fi

    echo
    echo "    Dein Code:  $code"
    echo
    echo "    Bestätige ihn im Browser. Er wird gleich geöffnet:"
    echo "    $url"
    echo
    open "$url" 2>/dev/null

    for versuch in $(seq 1 90); do
        sleep 2
        antwort="$(curl -sS -m 10 -X POST "$SERVER/api/pair/poll" \
            -H 'Content-Type: application/json' -H 'Accept: application/json' \
            -d "{\"pairing_id\":$pairing_id}")"
        status="$(json_feld "$antwort" status)"

        case "$status" in
            verbunden)
                token="$(json_feld "$antwort" token)"
                mkdir -p "$CONFIG_DIR"
                umask 077
                cat > "$CONFIG" <<EOF
# Vom Verbinden angelegt — enthält ein Zugangstoken, nicht weitergeben.
SERVER="$SERVER"
ARCHIVE_ROOT="$ARCHIVE_ROOT"
TOKEN="$token"
SYNCTHING_FOLDER="$SYNCTHING_FOLDER"
EOF
                chmod 600 "$CONFIG"
                echo "Verbunden als $(json_feld "$antwort" user), Rechner: $(json_feld "$antwort" device)"
                echo "Token liegt in $CONFIG"
                return 0
                ;;
            abgelaufen)
                echo "Der Code ist abgelaufen. Nochmal starten." >&2
                return 1
                ;;
        esac
        printf '.'
    done

    echo >&2
    echo "Keine Bestätigung bekommen." >&2
    return 1
}

# --- Syncthing ---------------------------------------------------------
# Zwei Wege, beide ohne API-Schlüssel:
#   Läuft es?    /rest/noauth/health — der einzige Endpunkt ohne Schlüssel.
#   Welche ID?   das syncthing-Binary selbst, das seine Konfiguration kennt.
# Fehlt beides, bleibt alles leer und nichts geht kaputt. Die Zuordnung
# Geräte-ID → Rechner lässt sich dann im Browser von Hand setzen.

SYNCTHING_GUI="${LOGICARCHIVE_SYNCTHING:-http://127.0.0.1:8384}"

syncthing_laeuft() {
    local antwort
    antwort="$(curl -sS -m 3 "$SYNCTHING_GUI/rest/noauth/health" 2>/dev/null)" || return 1
    printf '%s' "$antwort" | grep -q '"OK"'
}

# Den Musikordner anhalten, solange ein Archivprojekt offen ist.
#
# Gefährlich ist die Gegenrichtung: eine Änderung von außen, die in ein Paket
# geschrieben wird, das Logic gerade offen hält.
#
# Entscheidend ist dabei die Markierungsdatei: Eine Pause, die wir selbst
# gesetzt haben, dürfen wir aufheben. Eine Pause, die jemand anders gesetzt
# hat, nicht — der hat sich etwas dabei gedacht. Ohne diese Unterscheidung
# hebt der Wächter fremde Pausen auf, und das kostet im Zweifel Gigabyte.
MARKIERUNG="$CONFIG_DIR/pausiert-von-uns"

markierung_gesetzt() {
    [ -f "$MARKIERUNG" ] && [ "$(cat "$MARKIERUNG" 2>/dev/null)" = "$SYNCTHING_FOLDER" ]
}

pausierung_nachfuehren() {
    [ -z "${SYNCTHING_FOLDER:-}" ] && return 0
    command -v syncthing >/dev/null 2>&1 || return 0

    local offen ist vonuns
    offen=false
    [ -n "$1" ] && offen=true

    ist="$(syncthing cli config folders "$SYNCTHING_FOLDER" paused get 2>/dev/null | tr -d '[:space:]')"
    case "$ist" in
        true|false) ;;
        *) return 0 ;;   # Ordner unbekannt oder Syncthing aus
    esac

    vonuns=false
    markierung_gesetzt && vonuns=true

    if [ "$offen" = true ] && [ "$ist" = false ]; then
        if syncthing cli config folders "$SYNCTHING_FOLDER" paused set true >/dev/null 2>&1; then
            mkdir -p "$CONFIG_DIR"
            printf '%s' "$SYNCTHING_FOLDER" > "$MARKIERUNG"
            echo "Musikordner angehalten (Projekt offen)"
        fi
        return 0
    fi

    if [ "$offen" = false ] && [ "$ist" = true ]; then
        if [ "$vonuns" = true ]; then
            if syncthing cli config folders "$SYNCTHING_FOLDER" paused set false >/dev/null 2>&1; then
                rm -f "$MARKIERUNG"
                echo "Musikordner freigegeben"
            fi
        else
            echo "Musikordner ist pausiert, aber nicht von mir — unangetastet"
        fi
        return 0
    fi

    # Läuft bereits und unsere Markierung ist veraltet.
    if [ "$offen" = false ] && [ "$ist" = false ] && [ "$vonuns" = true ]; then
        rm -f "$MARKIERUNG"
    fi
}

syncthing_id() {
    command -v syncthing >/dev/null 2>&1 || return 1

    local id

    # Laufende Instanz fragen (neuere Versionen).
    id="$(syncthing cli show system 2>/dev/null \
        | /usr/bin/python3 -I -c 'import json,sys
try: print(json.load(sys.stdin).get("myID",""))
except Exception: pass' 2>/dev/null)"

    # Sonst aus der Konfiguration lesen, ohne dass Syncthing laufen muss.
    [ -z "$id" ] && id="$(syncthing device-id 2>/dev/null)"
    [ -z "$id" ] && id="$(syncthing --device-id 2>/dev/null)"

    [ -z "$id" ] && return 1

    # Die ersten sieben Zeichen — genau die stehen in Syncthings
    # modifiedBy-Feld.
    printf '%s' "$id" | tr -d '[:space:]' | cut -c1-7
}

# --- Logic -------------------------------------------------------------

offene_projekte() {
    lsof -c "Logic Pro" -Fn 2>/dev/null \
        | grep '^n' \
        | sed 's/^n//' \
        | grep -o '^.*\.logicx' \
        | sort -u
}

als_json() {
    local erste=1 relativ
    printf '{"open":['
    while IFS= read -r pfad; do
        [ -z "$pfad" ] && continue
        case "$pfad" in
            "$ARCHIVE_ROOT"/*) relativ="${pfad#"$ARCHIVE_ROOT"/}" ;;
            *) continue ;;
        esac
        [ $erste -eq 0 ] && printf ','
        printf '"%s"' "$(printf '%s' "$relativ" | sed 's/\\/\\\\/g; s/"/\\"/g')"
        erste=0
    done
    printf ']}'
}

melden() {
    if [ -z "$TOKEN" ]; then
        echo "Noch nicht verbunden. Einmal '$0 pair' ausführen." >&2
        return 1
    fi

    local nutzlast st_id antwort offene
    offene="$(offene_projekte)"
    nutzlast="$(printf '%s' "$offene" | als_json)"
    st_id="$(syncthing_id 2>/dev/null)"

    pausierung_nachfuehren "$offene"

    # Syncthing-ID und eigene Wurzel anhängen, damit der Server beides kennt.
    nutzlast="$(printf '%s' "$nutzlast" | /usr/bin/python3 -I -c '
import json, sys
d = json.load(sys.stdin)
if sys.argv[1]:
    d["syncthing_device"] = sys.argv[1]
d["archive_root"] = sys.argv[2]
print(json.dumps(d))
' "$st_id" "$ARCHIVE_ROOT")"

    antwort="$(curl -sS -m 10 -X POST "$SERVER/api/agent/report" \
        -H "Authorization: Bearer $TOKEN" \
        -H 'Content-Type: application/json' -H 'Accept: application/json' \
        -d "$nutzlast")" || {
        echo "Meldung fehlgeschlagen" >&2
        return 1
    }

    # Letzten erfolgreichen Aufruf festhalten — mehr weiß auch eine
    # Menüleiste nicht über die Verbindung.
    mkdir -p "$CONFIG_DIR"
    printf '%s' "$antwort" > "$CONFIG_DIR/letzte-meldung.json"
    date +%s > "$CONFIG_DIR/letzte-meldung.zeit"

    echo "$antwort"
}

# Genau das, was später in der Menüleiste stehen soll.
status() {
    local antwort alter zeit st_id

    echo "Rechner"
    if [ -n "$TOKEN" ]; then
        echo "  verbunden mit $SERVER"
    else
        echo "  nicht verbunden — '$0 pair' ausführen"
    fi
    echo "  Archiv: $ARCHIVE_ROOT"
    [ -d "$ARCHIVE_ROOT" ] || echo "  ACHTUNG: dieser Ordner existiert hier nicht"

    echo
    echo "Logic"
    if pgrep -q -x "Logic Pro"; then
        local projekte
        projekte="$(offene_projekte)"
        if [ -z "$projekte" ]; then
            echo "  läuft, kein Projekt aus dem Archiv offen"
        else
            printf '%s\n' "$projekte" | sed "s|^$ARCHIVE_ROOT/|  offen: |"
        fi
    else
        echo "  läuft nicht"
    fi

    echo
    echo "Syncthing"
    if syncthing_laeuft; then
        echo "  läuft"
    else
        echo "  läuft nicht oder nicht erreichbar"
    fi
    if [ -n "${SYNCTHING_FOLDER:-}" ]; then
        local ist
        ist="$(syncthing cli config folders "$SYNCTHING_FOLDER" paused get 2>/dev/null | tr -d '[:space:]')"
        case "$ist" in
            true) markierung_gesetzt \
                    && echo "  Musikordner: angehalten (von mir)" \
                    || echo "  Musikordner: pausiert, aber nicht von mir" ;;
            false) echo "  Musikordner: läuft" ;;
            *) echo "  Musikordner: Zustand nicht lesbar" ;;
        esac
    fi
    st_id="$(syncthing_id 2>/dev/null)"
    if [ -n "$st_id" ]; then
        echo "  Geräte-ID: $st_id"
    else
        echo "  Geräte-ID nicht auslesbar — im Browser von Hand zuordnen"
    fi

    echo
    echo "Server"
    if [ -f "$CONFIG_DIR/letzte-meldung.zeit" ]; then
        zeit="$(cat "$CONFIG_DIR/letzte-meldung.zeit")"
        alter=$(( $(date +%s) - zeit ))
        echo "  letzte erfolgreiche Meldung vor ${alter}s"
        antwort="$(cat "$CONFIG_DIR/letzte-meldung.json")"
        printf '%s' "$antwort" | /usr/bin/python3 -I -c '
import json, sys
try:
    d = json.load(sys.stdin)
except Exception:
    sys.exit(0)
print("  meldet als", d.get("benutzer"), "/", d.get("gerät"))
print("  gemeldet:", d.get("gemeldet"), "erkannt:", d.get("erkannt"))
if d.get("unbekannt"):
    print("  ACHTUNG: unbekannte Pfade:", ", ".join(d["unbekannt"][:3]))
if d.get("wurzel_passt") is False:
    print("  ACHTUNG: Archivordner heißt beim Server anders:", d.get("wurzel_server"))
if not d.get("syncthing_bekannt"):
    print("  Syncthing-ID ist dem Server noch nicht bekannt")
'
    else
        echo "  noch nie erfolgreich gemeldet"
    fi
}

case "${1:-report}" in
    pair) verbinden ;;
    report) melden ;;
    status) status ;;
    *) echo "Benutzung: $0 [pair|report|status]" >&2; exit 2 ;;
esac

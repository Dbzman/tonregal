#!/bin/sh
# Wartet, bis Tonregal beendet oder abgestürzt ist, und setzt dann die Ordner
# fort, die Tonregal in Syncthing angehalten hat.
#
# Aufruf: sync-fortsetzen.sh <Prozessnummer> <Syncthing> <Liste der Ordner>

while kill -0 "$1" 2>/dev/null; do
    # Ohne Liste ist nichts mehr angehalten.
    [ -f "$3" ] || exit 0
    sleep 2
done

[ -f "$3" ] || exit 0

while IFS= read -r ordner; do
    [ -z "$ordner" ] || "$2" cli config folders "$ordner" paused set false </dev/null || exit 1
done < "$3"

rm -f "$3"

#!/bin/bash
#
# Baut Tonregal als eigenständiges Programm: ein DMG zum Weitergeben und ein
# ZIP, aus dem sich eine vorhandene App aktualisiert.
#
#   ./mac/app-bauen.sh          für Macs mit Apple-Chip
#   ./mac/app-bauen.sh x64      für Macs mit Intel-Chip
#
# Ohne Entwickler-ID wird nur ad-hoc signiert. Wer die App bekommt, muss sie
# beim ersten Start einmal in den Systemeinstellungen unter „Datenschutz &
# Sicherheit" freigeben.

set -euo pipefail

cd "$(dirname "$0")/.."

ARCH="${1:-arm64}"
DIST="nativephp/electron/dist"
[ "$ARCH" = "x64" ] && ORDNER="$DIST/mac" || ORDNER="$DIST/mac-$ARCH"
APP="$ORDNER/Tonregal.app"

rm -rf "$DIST"

[ -n "${BOUNCE_IST_GEBAUT:-}" ] || ./mac/bounce-bauen.sh "$ARCH"

# NativePHP legt Electron auf einen älteren Stand fest. Die Browser-Engine
# darin braucht aber die Sicherheitskorrekturen. Die Versionssprünge bleiben
# in dem, was NativePHP erlaubt.
(
    cd vendor/nativephp/desktop/resources/electron
    npm update electron axios --package-lock-only --no-audit --no-fund
    npm audit fix --package-lock-only --no-fund >/dev/null || true
    echo "Electron $(node -p 'require("./package-lock.json").packages["node_modules/electron"].version')"
    npm audit --omit=dev || true
)

# Signiert wird unten selbst: electron-builder lässt ohne Entwickler-ID eine
# halbe Signatur stehen, und macOS hält die App dann für beschädigt.
CSC_IDENTITY_AUTO_DISCOVERY=false php artisan native:build mac "$ARCH" --no-interaction

codesign --force --deep --sign - "$APP"
codesign --verify --deep --strict "$APP"
codesign --verify --strict "$APP/Contents/Resources/build/app/resources/Tonregal Bounce.app"

# Die mitgebauten Pakete enthalten noch die unsignierte App.
rm -f "$DIST"/*.dmg "$DIST"/*.zip "$DIST"/*.blockmap

ditto -c -k --sequesterRsrc --keepParent "$APP" "$DIST/Tonregal-$ARCH.zip"

INHALT="$(mktemp -d)"
trap 'rm -rf "$INHALT" "$INHALT.dmg"' EXIT
ditto "$APP" "$INHALT/Tonregal.app"
ln -s /Applications "$INHALT/Programme"

# hdiutil scheitert gelegentlich ohne erkennbaren Grund und klappt beim
# nächsten Mal.
mehrmals() {
    for versuch in 1 2 3; do
        "$@" && return 0
        echo "Versuch $versuch fehlgeschlagen: $*" >&2
        sleep 3
    done
    return 1
}

# In zwei Schritten: Direkt mit ULMO angelegt wird die Datei viel größer.
mehrmals hdiutil create -ov -volname Tonregal -srcfolder "$INHALT" -format UDRO "$INHALT.dmg"
mehrmals hdiutil convert "$INHALT.dmg" -format ULMO -ov -o "$DIST/Tonregal-$ARCH.dmg"

echo "Fertig: $(pwd)/$DIST/Tonregal-$ARCH.dmg"

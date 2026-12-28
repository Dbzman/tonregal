#!/bin/bash
#
# Baut „Tonregal Bounce", das Logic für Tonregal bedient, siehe
# mac/Bounce/main.swift. Wird von app-bauen.sh aufgerufen.
#
#   ./mac/bounce-bauen.sh [arm64|x64]

set -euo pipefail

cd "$(dirname "$0")/.."

ARCH="${1:-arm64}"
[ "$ARCH" = "x64" ] && ZIEL="x86_64" || ZIEL="$ARCH"
APP="resources/Tonregal Bounce.app"
ID="eu.dbzman-online.tonregal.bounce"

rm -rf "$APP"
mkdir -p "$APP/Contents/MacOS" "$APP/Contents/Resources"
cp public/icon.icns "$APP/Contents/Resources/"

# Die Version bleibt gleich: Ohne Zertifikat würde jede Änderung hier die
# Freigabe unter „Bedienungshilfen" ungültig machen.
cat > "$APP/Contents/Info.plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>CFBundleName</key><string>Tonregal Bounce</string>
    <key>CFBundleDisplayName</key><string>Tonregal Bounce</string>
    <key>CFBundleExecutable</key><string>Tonregal Bounce</string>
    <key>CFBundleIdentifier</key><string>$ID</string>
    <key>CFBundleIconFile</key><string>icon</string>
    <key>CFBundlePackageType</key><string>APPL</string>
    <key>CFBundleShortVersionString</key><string>1.0</string>
    <key>CFBundleVersion</key><string>1</string>
    <key>LSMinimumSystemVersion</key><string>13.0</string>
    <key>LSUIElement</key><true/>
</dict>
</plist>
PLIST

swiftc -O -target "$ZIEL-apple-macos13.0" -o "$APP/Contents/MacOS/Tonregal Bounce" mac/Bounce/*.swift

# Mit einem Zertifikat gilt die Freigabe auch für spätere Fassungen, ohne nur
# für genau diese. Es darf selbst erstellt sein, muss aber geheim bleiben.
SCHLUESSELBUND="${TONREGAL_SCHLUESSELBUND:-$HOME/.config/tonregal/signatur.keychain-db}"
PASSWORT="${SCHLUESSELBUND%.keychain-db}.passwort"

if [ -f "$SCHLUESSELBUND" ]; then
    security unlock-keychain -p "$(cat "$PASSWORT")" "$SCHLUESSELBUND"
    ZERTIFIKAT="$(security find-certificate -c "Tonregal Bounce Signatur" -Z "$SCHLUESSELBUND" | awk '/SHA-1/ { print $3 }')"
    codesign --force --timestamp=none --keychain "$SCHLUESSELBUND" --sign "$ZERTIFIKAT" --identifier "$ID" "$APP"
else
    echo "Kein Zertifikat gefunden, die Freigabe gilt nur für diese Fassung."
    codesign --force --sign - --identifier "$ID" "$APP"
fi

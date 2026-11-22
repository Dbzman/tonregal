#!/bin/bash
#
# Baut die Menüleisten-App. Ohne Xcode-Projekt, nur swiftc.
#
#   ./mac/build.sh            bauen
#   ./mac/build.sh --run      bauen und starten
#
# Die App läuft bewusst OHNE Sandbox — sie muss lsof auf den Logic-Prozess
# ausführen und das Archiv lesen. Sie kommt deshalb nie aus dem App Store.
# Hier wird ad-hoc signiert, das reicht auf dem eigenen Rechner. Für den
# Rechner von jemand anderem braucht es eine Developer-ID und Notarisierung,
# sonst muss derjenige sie beim ersten Start über Rechtsklick → Öffnen
# freigeben.

set -euo pipefail

cd "$(dirname "$0")"

NAME="Logic-Archiv"
BUNDLE="$NAME.app"
ID="eu.dbzman.logicarchive"

rm -rf "$BUNDLE"
mkdir -p "$BUNDLE/Contents/MacOS" "$BUNDLE/Contents/Resources"

cat > "$BUNDLE/Contents/Info.plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<plist version="1.0">
<dict>
    <key>CFBundleName</key><string>$NAME</string>
    <key>CFBundleDisplayName</key><string>$NAME</string>
    <key>CFBundleExecutable</key><string>$NAME</string>
    <key>CFBundleIdentifier</key><string>$ID</string>
    <key>CFBundlePackageType</key><string>APPL</string>
    <key>CFBundleShortVersionString</key><string>1.0</string>
    <key>CFBundleVersion</key><string>1</string>
    <key>LSMinimumSystemVersion</key><string>13.0</string>

    <!-- Kein Dock-Symbol, nur Menüleiste -->
    <key>LSUIElement</key><true/>

    <!-- Der Server ist frei konfigurierbar und läuft im eigenen Netz,
         anfangs ohne TLS. Sobald er per https erreichbar ist, kann dieser
         Block raus.
         Achtung: NSAllowsLocalNetworking darf hier NICHT danebenstehen —
         seine bloße Anwesenheit lässt macOS NSAllowsArbitraryLoads
         ignorieren, und es deckt nur .local und Namen ohne Punkt ab. -->
    <key>NSAppTransportSecurity</key>
    <dict>
        <key>NSAllowsArbitraryLoads</key><true/>
    </dict>

    <!-- Damit "In Logic öffnen" aus dem Browser hier landet -->
    <key>CFBundleURLTypes</key>
    <array>
        <dict>
            <key>CFBundleURLName</key><string>$ID</string>
            <key>CFBundleURLSchemes</key>
            <array><string>logicarchive</string></array>
        </dict>
    </array>
</dict>
</plist>
PLIST

echo "Übersetze …"
swiftc -O \
    -target arm64-apple-macos13.0 \
    -framework AppKit -framework ServiceManagement \
    -o "$BUNDLE/Contents/MacOS/$NAME" \
    Sources/*.swift

echo "Signiere (ad-hoc) …"
codesign --force --sign - --identifier "$ID" "$BUNDLE"

echo "Fertig: $(pwd)/$BUNDLE"

if [ "${1:-}" = "--run" ]; then
    pkill -f "$BUNDLE/Contents/MacOS/$NAME" 2>/dev/null || true
    open "$BUNDLE"
    echo "Gestartet — das Symbol steht rechts in der Menüleiste."
fi

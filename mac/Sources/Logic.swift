import AppKit
import Foundation

/// Findet heraus, welche Projekte Logic gerade offen hat.
enum Logic {
    static let prozessName = "Logic Pro"

    static var läuft: Bool {
        NSWorkspace.shared.runningApplications.contains {
            $0.localizedName == prozessName || $0.bundleIdentifier == "com.apple.logic10"
        }
    }

    /// Logic hält auch auf seine eigenen Vorlagen und Loop-Bibliotheken
    /// Dateien offen — die sind keine geöffneten Projekte.
    private static let eigeneBibliothek = [
        "/Logic Pro Library.bundle/",
        "/Applications/Logic Pro.app/",
    ]

    /// Alle Projekte, die Logic offen hat, getrennt nach „im Archiv" und
    /// „woanders". Letzteres nur als Zahl, damit die Menüleiste erklären
    /// kann, warum nichts gemeldet wird.
    static func offeneProjekte(unterhalb wurzel: String) -> [String] {
        aufgeteilt(unterhalb: wurzel).imArchiv
    }

    static func aufgeteilt(unterhalb wurzel: String) -> (imArchiv: [String], woanders: Int) {
        guard läuft else { return ([], 0) }

        let aufruf = Process()
        aufruf.executableURL = URL(fileURLWithPath: "/usr/sbin/lsof")
        aufruf.arguments = ["-c", prozessName, "-Fn"]

        let rohr = Pipe()
        aufruf.standardOutput = rohr
        aufruf.standardError = FileHandle.nullDevice

        do {
            try aufruf.run()
        } catch {
            return ([], 0)
        }

        let daten = rohr.fileHandleForReading.readDataToEndOfFile()
        aufruf.waitUntilExit()

        guard let text = String(data: daten, encoding: .utf8) else { return ([], 0) }

        let präfix = wurzel.hasSuffix("/") ? wurzel : wurzel + "/"
        var imArchiv = Set<String>()
        var woanders = Set<String>()

        for zeile in text.split(separator: "\n") where zeile.hasPrefix("n") {
            let pfad = String(zeile.dropFirst())
            guard let ende = pfad.range(of: ".logicx") else { continue }

            let paket = String(pfad[pfad.startIndex..<ende.upperBound])

            if paket.hasPrefix(präfix) {
                imArchiv.insert(String(paket.dropFirst(präfix.count)))
            } else if !eigeneBibliothek.contains(where: { paket.contains($0) }) {
                woanders.insert(paket)
            }
        }

        return (imArchiv.sorted(), woanders.count)
    }
}

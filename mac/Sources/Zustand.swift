import Foundation

/// Schreibt mit, was zuletzt passiert ist — damit man nachsehen kann, wenn
/// die Menüleiste nur „Fehler" sagt.
enum Protokoll {
    static let datei = Config.directory.appendingPathComponent("app.log")

    static func schreibe(_ text: String) {
        let zeile = "\(ISO8601DateFormatter().string(from: Date()))  \(text)\n"

        try? FileManager.default.createDirectory(at: Config.directory, withIntermediateDirectories: true)

        if let griff = try? FileHandle(forWritingTo: datei) {
            griff.seekToEndOfFile()
            griff.write(Data(zeile.utf8))
            try? griff.close()
        } else {
            try? zeile.write(to: datei, atomically: true, encoding: .utf8)
        }
    }
}

/// Alles, was die Menüleiste anzeigt, an einer Stelle.
struct Zustand {
    var config = Config.load()
    var logicLäuft = false
    var offeneProjekte: [String] = []
    var offeneFremde = 0
    var syncthingLäuft = false
    var syncthingID: String?
    var letzteMeldung: Meldung?
    var letzterFehler: String?
    var syncPausiert: Bool?
    var fremdePause = false
    var vorbereitung: Vorbereitung.Ergebnis = .keinOrdner

    var archivVorhanden: Bool {
        FileManager.default.fileExists(atPath: config.archiveRoot)
    }

    /// Eine Zeile, die sagt, ob alles in Ordnung ist.
    var kurzfassung: String {
        if !config.isPaired { return "nicht verbunden" }
        if let letzterFehler { return letzterFehler }
        if !archivVorhanden { return "Archivordner fehlt" }
        if let m = letzteMeldung, m.gemeldet > 0, m.erkannt == 0 {
            return "Projekte dem Server unbekannt"
        }
        if letzteMeldung?.wurzelPasst == false { return "anderer Archivordner als beim Server" }
        return offeneProjekte.isEmpty ? "bereit" : "\(offeneProjekte.count) offen"
    }

    var inOrdnung: Bool {
        config.isPaired && letzterFehler == nil && archivVorhanden
            && letzteMeldung?.wurzelPasst != false
    }

    func projektName(_ relativerPfad: String) -> String {
        (relativerPfad as NSString).lastPathComponent
            .replacingOccurrences(of: ".logicx", with: "")
    }
}

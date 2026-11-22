import Foundation

/// Beides ohne API-Schlüssel: der offene Health-Endpunkt und das Binary selbst.
enum Syncthing {
    static let gui = ProcessInfo.processInfo.environment["LOGICARCHIVE_SYNCTHING"]
        ?? "http://127.0.0.1:8384"

    static func läuft(fertig: @escaping (Bool) -> Void) {
        guard let url = URL(string: "\(gui)/rest/noauth/health") else {
            fertig(false)
            return
        }

        var anfrage = URLRequest(url: url)
        anfrage.timeoutInterval = 3

        URLSession.shared.dataTask(with: anfrage) { daten, _, _ in
            let text = daten.flatMap { String(data: $0, encoding: .utf8) } ?? ""
            fertig(text.contains("\"OK\""))
        }.resume()
    }

    /// Die ersten sieben Zeichen — genau die stehen in modifiedBy.
    static func geräteID() -> String? {
        for argumente in [["cli", "show", "system"], ["device-id"], ["--device-id"]] {
            guard let ausgabe = binärAufruf(argumente) else { continue }

            var id = ausgabe.trimmingCharacters(in: .whitespacesAndNewlines)

            if argumente.first == "cli" {
                guard let daten = ausgabe.data(using: .utf8),
                      let json = try? JSONSerialization.jsonObject(with: daten) as? [String: Any],
                      let myID = json["myID"] as? String
                else { continue }
                id = myID
            }

            guard id.count >= 7 else { continue }

            return String(id.prefix(7))
        }

        return nil
    }

    // MARK: - Ordner anhalten
    //
    // Gefährlich ist nicht, dass Syncthing beim Speichern liest — dann holt es
    // die Datei eben nochmal. Gefährlich ist die Gegenrichtung: eine Änderung
    // von außen, die in ein Paket geschrieben wird, das Logic gerade offen
    // hält. Deshalb wird der Ordner angehalten, solange ein Archivprojekt
    // offen ist.
    //
    // Bewusst zustandsgesteuert und nicht flankengesteuert: Es wird bei jedem
    // Durchlauf der Ist-Zustand gelesen und nur bei Abweichung gesetzt. Stürzt
    // die App ab, bleibt kein Ordner für immer angehalten — der nächste Start
    // räumt das von selbst auf.

    static func pausiert(ordner: String) -> Bool? {
        guard let ausgabe = binärAufruf(["cli", "config", "folders", ordner, "paused", "get"])
        else { return nil }

        switch ausgabe.trimmingCharacters(in: .whitespacesAndNewlines).lowercased() {
        case let wert where wert.hasPrefix("true"): return true
        case let wert where wert.hasPrefix("false"): return false
        default: return nil
        }
    }

    @discardableResult
    static func setzePausiert(ordner: String, _ wert: Bool) -> Bool {
        binärAufruf(["cli", "config", "folders", ordner, "paused", "set", wert ? "true" : "false"]) != nil
    }

    private static func binärAufruf(_ argumente: [String]) -> String? {
        let pfade = ["/opt/homebrew/bin/syncthing", "/usr/local/bin/syncthing"]
        guard let pfad = pfade.first(where: { FileManager.default.isExecutableFile(atPath: $0) })
        else { return nil }

        let aufruf = Process()
        aufruf.executableURL = URL(fileURLWithPath: pfad)
        aufruf.arguments = argumente

        let rohr = Pipe()
        aufruf.standardOutput = rohr
        aufruf.standardError = FileHandle.nullDevice

        guard (try? aufruf.run()) != nil else { return nil }

        let daten = rohr.fileHandleForReading.readDataToEndOfFile()
        aufruf.waitUntilExit()

        guard aufruf.terminationStatus == 0 else { return nil }

        return String(data: daten, encoding: .utf8)
    }
}

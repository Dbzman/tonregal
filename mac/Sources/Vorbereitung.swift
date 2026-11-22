import Foundation

/// Bereitet den Musikordner für Syncthing vor.
///
/// Arbeitsteilung, bewusst eng gezogen:
///
/// Die geteilte Musterdatei (.stignore-shared) wird NICHT von der App
/// angelegt. Sie wird mitsynchronisiert, und wenn mehrere Rechner sie
/// unabhängig erzeugen, entstehen Konfliktkopien oder sie überschreiben
/// sich gegenseitig. Sie anzulegen bleibt ein einmaliger Vorgang von Hand.
///
/// Die lokale .stignore dagegen wird nie synchronisiert und muss auf jedem
/// Knoten einzeln liegen — genau die Handarbeit, die der App zusteht. Sie
/// enthält nur die eine Einbindungszeile.
///
/// Die Reihenfolge ist dabei die ganze Vorsicht: Zeigt ein #include auf eine
/// fehlende Datei, hält Syncthing den Ordner an, und zwar lautlos. Deshalb
/// wird die Einbindung erst geschrieben, wenn die geteilte Datei schon da
/// ist.
enum Vorbereitung {
    static let geteilteDatei = ".stignore-shared"
    static let einbindung = "#include \(geteilteDatei)"

    enum Ergebnis: Equatable {
        case keinOrdner
        case wartetAufMuster
        case stehtSchon
        case angelegt
        case zurückgenommen
        case fremdeDatei

        var text: String? {
            switch self {
            case .keinOrdner, .stehtSchon: return nil
            case .wartetAufMuster: return "Ignorierliste fehlt noch im Ordner"
            case .angelegt: return "Ignorierliste eingebunden"
            case .zurückgenommen: return "Ignorierliste verschwunden, Einbindung entfernt"
            case .fremdeDatei: return "eigene .stignore vorhanden, nicht angefasst"
            }
        }
    }

    @discardableResult
    static func stIgnoreEinbinden(unterhalb wurzel: String) -> Ergebnis {
        let dateien = FileManager.default
        let ordner = URL(fileURLWithPath: wurzel, isDirectory: true)

        guard dateien.fileExists(atPath: ordner.path) else { return .keinOrdner }

        let geteilt = ordner.appendingPathComponent(geteilteDatei)
        let lokal = ordner.appendingPathComponent(".stignore")

        let zeilen = inhaltsZeilen(von: lokal)

        // Die Muster sind da: einbinden, falls noch nicht geschehen.
        guard !dateien.fileExists(atPath: geteilt.path) else {
            if zeilen == nil { return schreibe(nach: lokal) }
            if zeilen?.contains(einbindung) == true { return .stehtSchon }

            // Jemand hat hier etwas eigenes stehen — nicht überschreiben.
            return zeilen?.isEmpty == true ? schreibe(nach: lokal) : .fremdeDatei
        }

        // Die Muster sind weg. Zeigt unsere Einbindung noch darauf, hält
        // Syncthing den Ordner lautlos an — dann lieber die Einbindung
        // zurücknehmen. Ohne Muster werden ein paar GB zu viel übertragen,
        // das ist Lärm. Ein totes #include ist Stille, und die ist schlimmer.
        guard let zeilen, zeilen == [einbindung] else {
            // Entweder gar keine .stignore, oder eine fremde — beides in Ruhe
            // lassen.
            return .wartetAufMuster
        }

        do {
            try dateien.removeItem(at: lokal)
            return .zurückgenommen
        } catch {
            return .fremdeDatei
        }
    }

    /// Die bedeutungstragenden Zeilen einer .stignore, oder nil, wenn es
    /// keine gibt. Kommentare zählen nicht mit.
    private static func inhaltsZeilen(von datei: URL) -> [String]? {
        guard let text = try? String(contentsOf: datei, encoding: .utf8) else { return nil }

        return text
            .split(separator: "\n")
            .map { $0.trimmingCharacters(in: .whitespaces) }
            .filter { !$0.isEmpty && !$0.hasPrefix("//") }
    }

    private static func schreibe(nach datei: URL) -> Ergebnis {
        let inhalt = """
        // Von der Logic-Archiv-App angelegt.
        // Die Muster selbst stehen in \(geteilteDatei) und werden zwischen
        // allen Rechnern synchronisiert; diese Datei hier nicht.
        \(einbindung)

        """

        do {
            try inhalt.write(to: datei, atomically: true, encoding: .utf8)
            return .angelegt
        } catch {
            return .fremdeDatei
        }
    }
}

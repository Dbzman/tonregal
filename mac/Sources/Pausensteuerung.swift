import Foundation

/// Entscheidet, ob der Musikordner angehalten oder freigegeben wird.
///
/// Der Knackpunkt: Eine Pause, die wir selbst gesetzt haben, dürfen wir
/// aufheben. Eine Pause, die jemand anders gesetzt hat, nicht — der hat sich
/// etwas dabei gedacht. Unterscheiden lässt sich das nur, wenn wir uns
/// merken, dass wir es waren, und zwar auf der Platte. Im Arbeitsspeicher
/// wäre die Erinnerung nach einem Neustart weg, und genau dann würden wir
/// eine fremde Pause für unsere halten.
enum Pausensteuerung {
    enum Aktion: String, Equatable {
        case anhalten
        case freigeben
        case nichtsTun
        case fremdePauseInRuheLassen
        case markierungAufraeumen
    }

    /// Reine Entscheidung, ohne Seiteneffekte — damit sie prüfbar ist.
    ///
    /// - projektOffen: liegt ein Projekt AUS DEM ARCHIV in Logic offen
    /// - istPausiert: was Syncthing gerade meldet
    /// - vonUns: liegt unsere Markierung vor
    static func entscheide(projektOffen: Bool, istPausiert: Bool, vonUns: Bool) -> Aktion {
        switch (projektOffen, istPausiert, vonUns) {
        // Arbeiten beginnt, Ordner läuft noch: anhalten.
        case (true, false, _):
            return .anhalten

        // Schon pausiert — egal von wem, der Zweck ist erfüllt.
        case (true, true, _):
            return .nichtsTun

        // Arbeit vorbei, unsere Pause: aufheben. Das ist die Selbstheilung,
        // die auch nach einem Absturz greift, weil die Markierung liegen
        // bleibt.
        case (false, true, true):
            return .freigeben

        // Pausiert, aber nicht von uns: Finger weg.
        case (false, true, false):
            return .fremdePauseInRuheLassen

        // Läuft bereits, unsere Markierung ist veraltet.
        case (false, false, true):
            return .markierungAufraeumen

        case (false, false, false):
            return .nichtsTun
        }
    }

    // MARK: - Markierung auf der Platte

    static let markierung = Config.directory.appendingPathComponent("pausiert-von-uns")

    static func markierungGesetzt(fuer ordner: String) -> Bool {
        guard let inhalt = try? String(contentsOf: markierung, encoding: .utf8) else { return false }

        return inhalt.trimmingCharacters(in: .whitespacesAndNewlines) == ordner
    }

    static func setzeMarkierung(fuer ordner: String) {
        try? FileManager.default.createDirectory(at: Config.directory, withIntermediateDirectories: true)
        try? ordner.write(to: markierung, atomically: true, encoding: .utf8)
    }

    static func entferneMarkierung() {
        try? FileManager.default.removeItem(at: markierung)
    }
}

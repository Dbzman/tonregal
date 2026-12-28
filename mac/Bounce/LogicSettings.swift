import Foundation

/// Die Einstellungen aus dem Bounce-Dialog gelten in Logic für alle Projekte.
/// Für den eigenen Bounce werden sie passend gesetzt und danach zurückgestellt.
/// Die alten Werte liegen so lange auf der Platte, falls etwas dazwischenkommt.
struct LogicSettings {
    private static let domain = "com.apple.logic10" as CFString

    /// Nur eine unkomprimierte Datei samt Ausklang, und nichts darüber hinaus.
    private let wanted: [String: Any]
    private let backup: URL

    init(workspace: URL) {
        backup = workspace.appendingPathComponent("logic-einstellungen.plist")
        wanted = [
            "BounceDestinationTypes": 1,
            "BounceFileType": 1,
            "BounceAddEffectTail": true,
            "BounceAddToAudioWindow": false,
            "bounceAddToiTunes": false,
            "BounceSecondCycle": false,
            // Den Ordner schlägt der Sichern-Dialog vor. Sonst wäre es der,
            // in den zuletzt gebounct wurde, und der kann überall liegen.
            "defaultBouncePath": workspace.path,
        ]
    }

    func apply() {
        var before: [String: Any] = [:]

        for key in wanted.keys {
            before[key] = CFPreferencesCopyAppValue(key as CFString, Self.domain)
        }

        guard (before as NSDictionary).write(to: backup, atomically: true) else { return }

        for (key, value) in wanted {
            CFPreferencesSetAppValue(key as CFString, value as CFPropertyList, Self.domain)
        }

        CFPreferencesAppSynchronize(Self.domain)
    }

    func restore() {
        guard let before = NSDictionary(contentsOf: backup) as? [String: Any] else { return }

        for key in wanted.keys {
            CFPreferencesSetAppValue(key as CFString, before[key] as CFPropertyList?, Self.domain)
        }

        if CFPreferencesAppSynchronize(Self.domain) {
            try? FileManager.default.removeItem(at: backup)
        }
    }
}

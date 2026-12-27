import Foundation

/// Liegt in ~/.config/logicarchive/config, im selben Format wie das
/// Shell-Skript es schreibt — beide können nebeneinander laufen.
struct Config {
    var server: String
    var archiveRoot: String
    var token: String?

    /// Ordner-Id in Syncthing. Leer = Anhalten ist abgeschaltet.
    var syncthingFolder: String?

    static let directory = FileManager.default
        .homeDirectoryForCurrentUser
        .appendingPathComponent(".config/logicarchive", isDirectory: true)

    static let file = directory.appendingPathComponent("config")

    static func load() -> Config {
        var werte: [String: String] = [:]

        if let text = try? String(contentsOf: file, encoding: .utf8) {
            for zeile in text.split(separator: "\n") {
                let teile = zeile.split(separator: "=", maxSplits: 1).map(String.init)
                guard teile.count == 2, !teile[0].hasPrefix("#") else { continue }
                werte[teile[0].trimmingCharacters(in: .whitespaces)] =
                    teile[1].trimmingCharacters(in: CharacterSet(charactersIn: "\" \t"))
            }
        }

        let zuhause = FileManager.default.homeDirectoryForCurrentUser.path
        let umgebung = ProcessInfo.processInfo.environment

        return Config(
            server: umgebung["LOGICARCHIVE_SERVER"] ?? werte["SERVER"] ?? "https://logicarchive.test",
            archiveRoot: umgebung["LOGICARCHIVE_ROOT"] ?? werte["ARCHIVE_ROOT"]
                ?? "\(zuhause)/Music/Logic",
            token: werte["TOKEN"].flatMap { $0.isEmpty ? nil : $0 },
            syncthingFolder: werte["SYNCTHING_FOLDER"].flatMap { $0.isEmpty ? nil : $0 }
        )
    }

    func save() {
        try? FileManager.default.createDirectory(at: Config.directory, withIntermediateDirectories: true)

        let inhalt = """
        # Von der Logic-Archiv-App angelegt — enthält ein Zugangstoken.
        SERVER="\(server)"
        ARCHIVE_ROOT="\(archiveRoot)"
        TOKEN="\(token ?? "")"
        SYNCTHING_FOLDER="\(syncthingFolder ?? "")"

        """

        try? inhalt.write(to: Config.file, atomically: true, encoding: .utf8)
        try? FileManager.default.setAttributes([.posixPermissions: 0o600], ofItemAtPath: Config.file.path)
    }

    var isPaired: Bool { token?.isEmpty == false }
}

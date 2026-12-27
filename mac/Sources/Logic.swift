import AppKit
import Foundation

/// Findet heraus, welche Projekte Logic gerade offen hat.
///
/// Es gibt zwei Spuren, und keine reicht allein: Audiodateien hält Logic
/// offen, aber nicht jedes Projekt hat welche. Und beim Öffnen legt es einen
/// Autosave-Ordner an, oft leer, der nach dem Sichern erst einmal fehlt.
/// Deshalb gilt das zuletzt Gesehene weiter, bis Logic endet oder ein anderes
/// Archivprojekt auftaucht. Lieber zu lange angehalten als zu kurz.
enum Logic {
    static let prozessName = "Logic Pro"

    static var läuft: Bool {
        programm != nil
    }

    private static var programm: NSRunningApplication? {
        NSWorkspace.shared.runningApplications.first {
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
        guard let programm else {
            Gedächtnis.vergessen()
            return ([], 0)
        }

        // Ohne Startzeit lässt sich ein Rest eines Absturzes nicht erkennen,
        // dann zählt nur die Spur der offenen Dateien.
        let start = programm.launchDate ?? .distantFuture
        let sitzung = "\(programm.processIdentifier)@\(start.timeIntervalSince1970)"

        let geöffnet = mitOffenenDateien(unterhalb: wurzel)
        let gesehen = geöffnet.imArchiv.union(mitAutosave(unterhalb: wurzel, seit: start))

        return (Gedächtnis.ergänze(gesehen, sitzung: sitzung, wurzel: wurzel).sorted(), geöffnet.woanders)
    }

    private static func mitOffenenDateien(unterhalb wurzel: String) -> (imArchiv: Set<String>, woanders: Int) {
        let aufruf = Process()
        aufruf.executableURL = URL(fileURLWithPath: "/usr/sbin/lsof")
        aufruf.arguments = ["-nP", "-c", prozessName, "-Fn"]

        // Ohne UTF-8 schreibt lsof Umlaute als \xc3\xa4.
        aufruf.environment = ProcessInfo.processInfo.environment
            .merging(["LC_ALL": "en_US.UTF-8"]) { _, neu in neu }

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

        let präfix = mitSchrägstrich(wurzel)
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

        return (imArchiv, woanders.count)
    }

    /// Autosave-Ordner von vor dem Start von Logic sind Reste eines Absturzes.
    private static func mitAutosave(unterhalb wurzel: String, seit start: Date) -> Set<String> {
        let platte = FileManager.default
        let präfix = mitSchrägstrich(wurzel)
        var gefunden = Set<String>()

        guard let gang = platte.enumerator(atPath: wurzel) else { return [] }

        while let eintrag = gang.nextObject() as? String {
            guard eintrag.hasSuffix(".logicx") else { continue }
            gang.skipDescendants()

            let alternativen = präfix + eintrag + "/Alternatives"

            for alternative in (try? platte.contentsOfDirectory(atPath: alternativen)) ?? [] {
                let ordner = "\(alternativen)/\(alternative)/Autosave"

                let angaben = try? platte.attributesOfItem(atPath: ordner)

                if let geändert = angaben?[.modificationDate] as? Date, geändert >= start {
                    gefunden.insert(eintrag)
                }
            }
        }

        return gefunden
    }

    private static func mitSchrägstrich(_ pfad: String) -> String {
        pfad.hasSuffix("/") ? pfad : pfad + "/"
    }

    /// Was zuletzt offen war. Liegt auf der Platte, damit ein Neustart dieser
    /// App ein gesichertes, aber noch offenes Projekt nicht freigibt.
    private enum Gedächtnis {
        private static let schlüssel = "zuletztOffen"

        static func ergänze(_ gesehen: Set<String>, sitzung: String, wurzel: String) -> Set<String> {
            let ablage = UserDefaults.standard

            if !gesehen.isEmpty {
                ablage.set(["sitzung": sitzung, "wurzel": wurzel, "projekte": Array(gesehen)], forKey: schlüssel)
                return gesehen
            }

            guard let stand = ablage.dictionary(forKey: schlüssel),
                  stand["sitzung"] as? String == sitzung,
                  stand["wurzel"] as? String == wurzel,
                  let projekte = stand["projekte"] as? [String]
            else { return [] }

            return Set(projekte)
        }

        static func vergessen() {
            UserDefaults.standard.removeObject(forKey: schlüssel)
        }
    }
}

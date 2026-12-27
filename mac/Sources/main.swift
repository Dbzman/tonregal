import AppKit
import Foundation

// Die Entscheidungstabelle fürs Pausieren, vollständig und ohne Syncthing.
if CommandLine.arguments.contains("--pausentabelle") {
    print("Projekt offen | pausiert | von uns | Aktion")
    for offen in [false, true] {
        for pausiert in [false, true] {
            for vonUns in [false, true] {
                let aktion = Pausensteuerung.entscheide(
                    projektOffen: offen, istPausiert: pausiert, vonUns: vonUns
                )
                print(String(format: "%13@ | %8@ | %7@ | %@",
                             offen ? "ja" : "nein",
                             pausiert ? "ja" : "nein",
                             vonUns ? "ja" : "nein",
                             aktion.rawValue) as String)
            }
        }
    }
    exit(0)
}

// Nur die Erkennung, ohne zu melden oder Syncthing anzufassen.
if CommandLine.arguments.contains("--offen") {
    let geteilt = Logic.aufgeteilt(unterhalb: Config.load().archiveRoot)
    print("Logic \(Logic.läuft ? "läuft" : "aus"), im Archiv: \(geteilt.imArchiv), außerhalb: \(geteilt.woanders)")
    exit(0)
}

// Ohne Oberfläche prüfbar: zeigt genau das, was auch in der Menüleiste steht.
if CommandLine.arguments.contains("--probe") {
    var zustand = Zustand()
    zustand.logicLäuft = Logic.läuft
    zustand.offeneProjekte = Logic.offeneProjekte(unterhalb: zustand.config.archiveRoot)
    zustand.syncthingID = Syncthing.geräteID()

    print("Archiv:     \(zustand.config.archiveRoot) \(zustand.archivVorhanden ? "" : "(FEHLT)")")
    print("Server:     \(zustand.config.server)")
    print("Verbunden:  \(zustand.config.isPaired ? "ja" : "nein")")
    print("Logic:      \(zustand.logicLäuft ? "läuft" : "läuft nicht")")
    print("Offen:      \(zustand.offeneProjekte.isEmpty ? "–" : zustand.offeneProjekte.joined(separator: ", "))")
    print("Syncthing:  \(zustand.syncthingID ?? "ID nicht auslesbar")")

    let vorbereitung = Vorbereitung.stIgnoreEinbinden(unterhalb: zustand.config.archiveRoot)
    print("stignore:   \(vorbereitung)")

    let warte = DispatchSemaphore(value: 0)

    Syncthing.läuft { läuft in
        print("            \(läuft ? "läuft" : "nicht erreichbar")")
        warte.signal()
    }
    warte.wait()

    if zustand.config.isPaired {
        Server.melden(
            config: zustand.config,
            offen: zustand.offeneProjekte,
            syncthingID: zustand.syncthingID
        ) { ergebnis in
            switch ergebnis {
            case .success(let meldung):
                print("Meldung:    gemeldet \(meldung.gemeldet), erkannt \(meldung.erkannt)"
                    + ", als \(meldung.benutzer ?? "?") / \(meldung.gerät ?? "?")")
                if !meldung.unbekannt.isEmpty {
                    print("            unbekannt: \(meldung.unbekannt.joined(separator: ", "))")
                }
            case .failure(let fehler):
                print("Meldung:    FEHLER — \(fehler.localizedDescription)")
            }
            warte.signal()
        }
        warte.wait()
    }

    exit(0)
}

let app = NSApplication.shared
let delegate = AppDelegate()
app.delegate = delegate
app.setActivationPolicy(.accessory)
app.run()

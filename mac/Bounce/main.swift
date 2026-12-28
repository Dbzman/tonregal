// Tonregal Bounce: erzeugt die Audiodatei zu einem Logic-Projekt.
//
//   Tonregal Bounce <Projekt> <Arbeitsordner> <Zieldatei>
//   Tonregal Bounce --zuruecksetzen <Arbeitsordner>
//
// Das zweite stellt Logics Bounce-Einstellungen zurück, wenn ein Bounce
// abgebrochen ist, bevor er es selbst tun konnte.
//
// Logic lässt sich nicht fernsteuern, deshalb bedient dieses Programm seine
// Menüs und Dialoge über die Bedienungshilfen. Es ist ein eigenes Programm und
// kein Teil von Tonregal, damit die Freigabe dafür ein Update von Tonregal
// übersteht: Ohne Entwickler-ID gilt sie nur für genau dieselbe Datei.
//
// Gearbeitet wird an einer Kopie mit einmaligem Namen. Gedrückt wird nur, was
// zu diesem Namen gehört. So bleibt ein Projekt unberührt, das jemand
// währenddessen selbst öffnet.
//
// Wie es steht, liegt als stand.json im Arbeitsordner.

import AppKit

setbuf(stdout, nil)

if CommandLine.arguments.count == 5, CommandLine.arguments[1] == "--schneiden" {
    do {
        try Audio.finish(URL(fileURLWithPath: CommandLine.arguments[2]), to: URL(fileURLWithPath: CommandLine.arguments[3]), workspace: URL(fileURLWithPath: CommandLine.arguments[4]))
        exit(0)
    } catch {
        print(error.localizedDescription)
        exit(1)
    }
}

if CommandLine.arguments.count == 3, CommandLine.arguments[1] == "--zuruecksetzen" {
    // Ein laufendes Logic schriebe seine eigenen Werte beim Beenden wieder hin.
    guard Logic.runningApplication() == nil else { exit(1) }

    LogicSettings(workspace: URL(fileURLWithPath: CommandLine.arguments[2])).restore()
    exit(0)
}

guard CommandLine.arguments.count == 4 else {
    print("Aufruf: Tonregal Bounce <Projekt> <Arbeitsordner> <Zieldatei>")
    exit(64)
}

let job = Job(
    project: URL(fileURLWithPath: CommandLine.arguments[1]),
    workspace: URL(fileURLWithPath: CommandLine.arguments[2]),
    target: URL(fileURLWithPath: CommandLine.arguments[3])
)

exit(job.run() ? 0 : 1)

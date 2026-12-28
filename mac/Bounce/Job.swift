import AppKit
import ApplicationServices

struct Failure: LocalizedError {
    let errorDescription: String?

    /// Steht für alles, was auch jedes andere Projekt aufhielte.
    let reason: String?

    init(_ text: String, reason: String? = nil) {
        errorDescription = text
        self.reason = reason
    }
}

/// Der ganze Weg vom Projekt zur Audiodatei.
final class Job {
    private let project: URL
    private let workspace: URL
    private let target: URL
    private let copy: URL
    private var notices: [String] = []

    init(project: URL, workspace: URL, target: URL) {
        self.project = project
        self.workspace = workspace
        self.target = target
        copy = workspace.appendingPathComponent("Tonregal-Bounce \(UUID().uuidString.prefix(8)).logicx")
    }

    func run() -> Bool {
        // Sonst schläft der Mac mitten in einem langen Bounce ein.
        let activity = ProcessInfo.processInfo.beginActivity(options: [.idleSystemSleepDisabled, .userInitiated], reason: "Bounce läuft")
        defer { ProcessInfo.processInfo.endActivity(activity) }

        let settings = LogicSettings(workspace: workspace)

        do {
            try waitForPermission()

            guard Logic.runningApplication() == nil else {
                throw Failure("Logic läuft noch. Beende es zuerst.")
            }

            settings.restore()

            report("kopiert")
            try copyProject()

            settings.apply()

            let logic = Logic(document: copy)
            let audio: URL

            do {
                report("oeffnet")
                try logic.open { self.notices.append($0) }

                report("bounct")
                audio = try logic.bounce { self.notices.append($0) }
                logic.leave()
            } catch {
                // Ohne das ließe sich später nur raten, woran es lag.
                try? "\(Date()): \(error.localizedDescription)\n\(logic.describe())".write(to: workspace.appendingPathComponent("protokoll.txt"), atomically: true, encoding: .utf8)
                logic.leave()
                throw error
            }

            defer { try? FileManager.default.removeItem(at: audio) }

            report("schneidet")
            try Audio.finish(audio, to: target, workspace: workspace)

            // Vor der Meldung: Danach kann schon der nächste Bounce anfangen.
            settings.restore()
            clean()
            report("fertig")

            return true
        } catch {
            settings.restore()
            clean()
            report("fehler", error.localizedDescription, reason: (error as? Failure)?.reason)

            return false
        }
    }

    /// Fragt macOS nach der Freigabe und macht weiter, sobald sie da ist.
    private func waitForPermission() throws {
        guard !AXIsProcessTrusted() else { return }

        let key = "TONREGAL_WARTET_BIS"
        let deadline = ProcessInfo.processInfo.environment[key].flatMap(Double.init)

        if deadline == nil {
            report("freigabe")
            _ = AXIsProcessTrustedWithOptions([kAXTrustedCheckOptionPrompt.takeUnretainedValue() as String: true] as CFDictionary)
        }

        let end = deadline ?? Date().timeIntervalSince1970 + 600

        // Wurde ein alter Eintrag ersetzt, sieht ein laufendes Programm die
        // neue Freigabe nicht. Also fängt es unter derselben Nummer neu an.
        while Date().timeIntervalSince1970 < end {
            if wait(5, every: 1, until: { AXIsProcessTrusted() }) { return }

            setenv(key, String(end), 1)
            var arguments = CommandLine.arguments.map { strdup($0) } + [nil]
            execv(Bundle.main.executablePath ?? CommandLine.arguments[0], &arguments)
        }

        throw Failure("Die Freigabe für „Tonregal Bounce“ unter „Bedienungshilfen“ fehlt noch.", reason: "freigabe")
    }

    /// Auf derselben Platte kostet die Kopie weder Zeit noch Platz.
    private func copyProject() throws {
        do {
            try FileManager.default.copyItem(at: project, to: copy)
        } catch {
            throw Failure("Das Projekt ließ sich nicht kopieren.")
        }
    }

    private func clean() {
        try? FileManager.default.removeItem(at: copy)
    }

    private func report(_ state: String, _ text: String? = nil, reason: String? = nil) {
        var data: [String: Any] = ["stand": state, "pid": ProcessInfo.processInfo.processIdentifier, "hinweise": notices]
        data["text"] = text
        data["grund"] = reason
        print(state, text ?? "")

        if let json = try? JSONSerialization.data(withJSONObject: data, options: [.prettyPrinted, .withoutEscapingSlashes]) {
            try? json.write(to: workspace.appendingPathComponent("stand.json"), options: .atomic)
        }
    }
}

/// Wartet, bis etwas eintritt, höchstens so viele Sekunden.
func wait(_ seconds: Double, every interval: Double = 0.4, until condition: () throws -> Bool) rethrows -> Bool {
    let end = Date().addingTimeInterval(seconds)

    repeat {
        if try condition() { return true }
        Thread.sleep(forTimeInterval: interval)
    } while Date() < end

    return false
}

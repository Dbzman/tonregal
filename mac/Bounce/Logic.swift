import AppKit
import ApplicationServices

/// Bedient Logic, aber nur in Fenstern des einen übergebenen Projekts.
final class Logic {
    private static let bundle = "com.apple.logic10"

    /// So lange darf ein Bounce stehenbleiben, bis er als hängend gilt.
    private static let stall: Double = 180

    private let document: URL
    private let name: String
    private let fileName: String
    private let words: Words
    private var process: pid_t = 0

    init(document: URL) {
        self.document = document
        fileName = document.lastPathComponent
        name = document.deletingPathExtension().lastPathComponent
        words = Words(NSWorkspace.shared.urlForApplication(withBundleIdentifier: Self.bundle))
    }

    static func runningApplication() -> NSRunningApplication? {
        NSRunningApplication.runningApplications(withBundleIdentifier: bundle).first
    }

    /// Öffnet das Projekt im Hintergrund und wartet, bis es sich bouncen lässt.
    func open(notice: (String) -> Void) throws {
        guard let application = NSWorkspace.shared.urlForApplication(withBundleIdentifier: Self.bundle) else {
            throw Failure("Logic Pro ist auf diesem Mac nicht installiert.", reason: "logic")
        }

        let options = NSWorkspace.OpenConfiguration()
        options.activates = false
        options.addsToRecentItems = false

        let opened = DispatchSemaphore(value: 0)

        NSWorkspace.shared.open([document], withApplicationAt: application, configuration: options) { running, _ in
            self.process = running?.processIdentifier ?? 0
            opened.signal()
        }

        guard opened.wait(timeout: .now() + 120) == .success, process != 0 else {
            throw Failure("Logic ließ sich nicht starten.")
        }

        var openedAt: Date?

        let ready = try wait(900, every: 0.7) {
            try checkAlive()
            let blocked = try answerDialogs(notice)

            guard !blocked, !ownWindows().isEmpty else { return false }

            if menuItem(words.bounce)?.isEnabled == true { return true }

            // Im Hintergrund lässt Logic seine Menüs manchmal grau. Klappt es
            // vorne, bleibt es dort, bis der Bounce läuft.
            openedAt = openedAt ?? Date()

            if let since = openedAt, Date().timeIntervalSince(since) > 3 {
                comeForward()

                if canBounce(within: 4) { return true }

                stepBack()
                openedAt = Date()
            }

            return false
        }

        guard ready else { throw Failure("Logic hat das Projekt nicht fertig geöffnet.") }
    }

    /// Bounct das ganze Projekt und gibt die Datei zurück, die Logic abgelegt hat.
    func bounce(notice: (String) -> Void) throws -> URL {
        comeForward()
        defer { stepBack() }

        // Im ersten Dialog heißt der Knopf „OK", im Sichern-Dialog „Bouncen".
        var confirm: Element?
        var reason: Error = Failure("Der Bounce-Dialog von Logic ist nicht aufgegangen.")
        var forward = Date()
        let end = Date().addingTimeInterval(120)

        while Date() < end {
            try checkAlive()
            confirm = button(within: 0.1, where: { $0.title == "OK" })

            if confirm != nil { break }

            // Fehlende Plug-ins meldet Logic oft erst, wenn das Projekt schon
            // offen ist.
            if try answerDialogs(notice) { continue }

            guard canBounce(within: 3) else {
                // Wer nebenbei weiterarbeitet, holt sein Programm wieder vor.
                if Date().timeIntervalSince(forward) > 10 {
                    comeForward()
                    forward = Date()
                }

                continue
            }

            do {
                try choose(words.bounce)
                confirm = button(within: 10, where: { $0.title == "OK" })
            } catch {
                reason = error
            }

            if confirm != nil { break }
        }

        guard let confirm else { throw reason }

        confirm.press()

        guard let save = button(within: 30, where: { self.words.save.contains($0.title) || $0.text(kAXIdentifierAttribute) == "OKButton" }) else {
            throw Failure("Logic hat nicht gefragt, wohin der Bounce soll.")
        }

        save.press()
        _ = wait(10) { ownDialogs().isEmpty }
        stepBack()

        return try waitForFile(notice)
    }

    /// Schließt das Projekt ungesichert. Logic wird nur beendet, wenn sonst
    /// nichts offen ist.
    func leave() {
        guard process != 0, isAlive else { return }

        for _ in 0..<4 {
            guard let dialog = ownDialogs().first else { break }

            cancel(dialog)
            Thread.sleep(forTimeInterval: 1)
        }

        // Eine Meldung ohne Bezug zur Kopie hielte das Schließen auf.
        _ = wait(6) { (try? answerDialogs { _ in }) != true }

        if menuItem(words.close)?.isEnabled != true { comeForward() }
        defer { stepBack() }

        if !ownWindows().isEmpty, (try? choose(words.close)) != nil {
            _ = wait(60) {
                if let question = ownDialogs().first { discard(question) }

                return ownWindows().isEmpty
            }
        }

        guard windows().allSatisfy({ !$0.title.contains(".logicx") }) else { return }

        NSRunningApplication(processIdentifier: process)?.terminate()
        _ = wait(40) { !isAlive }
    }

    // MARK: - Fenster

    private var application: Element {
        let element = AXUIElementCreateApplication(process)
        AXUIElementSetMessagingTimeout(element, 5)

        return Element(raw: element)
    }

    private var isAlive: Bool { kill(process, 0) == 0 }

    private func checkAlive() throws {
        guard isAlive else { throw Failure("Logic hat sich unterwegs beendet.") }
    }

    private func windows() -> [Element] {
        var all = application.elements(kAXWindowsAttribute)

        // Nicht jeder Dialog steht in der Fensterliste.
        let others = [kAXFocusedWindowAttribute, kAXMainWindowAttribute].compactMap { application.element($0) }
            + application.children.filter { $0.role == kAXWindowRole }
            + all.filter(isProjectWindow).flatMap { $0.children.filter { $0.role == kAXSheetRole } }

        for window in others where !all.contains(where: { CFEqual($0.raw, window.raw) }) {
            all.append(window)
        }

        return all
    }

    private func isProjectWindow(_ window: Element) -> Bool {
        window.title.contains(".logicx")
    }

    private func ownWindows() -> [Element] {
        windows().filter { $0.title.hasPrefix(fileName) }
    }

    /// Alles, was Knöpfe zum Antworten hat und kein Projektfenster ist.
    private func dialogs() -> [Element] {
        windows().filter { !isProjectWindow($0) && !buttons($0).isEmpty }
    }

    /// Dialoge, in denen der einmalige Name der Kopie vorkommt.
    private func ownDialogs() -> [Element] {
        dialogs().filter { dialog in
            dialog.title.contains(name) || dialog.controls().contains {
                $0.text(kAXValueAttribute).contains(name) || $0.title.contains(name)
            }
        }
    }

    private func buttons(_ dialog: Element) -> [Element] {
        dialog.controls().filter { $0.role == kAXButtonRole && !$0.title.isEmpty && $0.isEnabled }
    }

    private func button(within seconds: Double, where matches: (Element) -> Bool) -> Element? {
        var found: Element?

        _ = wait(seconds) {
            found = ownDialogs().lazy.flatMap(buttons).first(where: matches)

            return found != nil
        }

        return found
    }

    private func cancel(_ dialog: Element) {
        let labelled = buttons(dialog).first { words.cancel.contains($0.title) || $0.text(kAXIdentifierAttribute) == "CancelButton" }

        (labelled ?? dialog.element(kAXCancelButtonAttribute))?.press()
    }

    private func canBounce(within seconds: Double) -> Bool {
        wait(seconds, every: 0.3) { menuItem(words.bounce)?.isEnabled == true }
    }

    /// macOS frischt die Antwort nur auf, wenn das Programm zwischendurch
    /// Ereignisse annimmt. Sonst bliebe es bei dem, was beim Start vorne war.
    private func frontmost() -> NSRunningApplication? {
        RunLoop.main.run(until: Date().addingTimeInterval(0.05))

        return NSWorkspace.shared.frontmostApplication
    }

    private func comeForward() {
        let front = frontmost()

        if front?.processIdentifier != process {
            before = front
            bringForward(process)
        }
    }

    /// Danach ist wieder vorne, womit gerade gearbeitet wurde. Wer inzwischen
    /// selbst gewechselt hat, bleibt dort.
    private func stepBack() {
        if let before, frontmost()?.processIdentifier == process {
            bringForward(before.processIdentifier)
        }

        before = nil
    }

    /// Von sich aus darf ein Programm im Hintergrund kein anderes nach vorne
    /// holen, über die Bedienungshilfen schon.
    private func bringForward(_ process: pid_t) {
        AXUIElementSetAttributeValue(AXUIElementCreateApplication(process), kAXFrontmostAttribute as CFString, kCFBooleanTrue)
    }

    /// Was in Logic zu sehen war, als etwas schiefging.
    func describe() -> String {
        guard isAlive else { return "Logic läuft nicht." }

        return windows().map { window in
            let details = isProjectWindow(window) ? [] : window.controls().prefix(120).map { "    " + $0.summary }

            return ([window.summary] + details).joined(separator: "\n")
        }.joined(separator: "\n") + "\nBouncen im Menü: \(menuItem(words.bounce)?.summary ?? "fehlt")\n"
    }

    // MARK: - Menü

    /// Wirkt auf das Projekt im vordersten Fenster von Logic. Ist das nicht die
    /// Kopie, hat jemand anderes übernommen.
    private func choose(_ titles: Set<String>) throws {
        let isOurs = wait(10) {
            let main = application.element(kAXMainWindowAttribute) ?? application.element(kAXFocusedWindowAttribute)

            return main?.title.hasPrefix(fileName) == true
        }

        guard isOurs else { throw Failure("In Logic wurde währenddessen etwas anderes geöffnet.") }

        guard let item = menuItem(titles), item.isEnabled else {
            throw Failure("Logic bietet das Bouncen gerade nicht an.")
        }

        item.press()
    }

    private func menuItem(_ titles: Set<String>) -> Element? {
        guard let bar = application.element(kAXMenuBarAttribute) else { return nil }

        // Apfel, Logic Pro, Ablage
        for menu in bar.children.dropFirst(2).prefix(1) {
            if let found = menu.descendants().first(where: { $0.role == kAXMenuItemRole && titles.contains($0.title) }) {
                return found
            }
        }

        return nil
    }

    // MARK: - Dialoge

    /// Beim Öffnen meldet Logic fehlende Plug-ins und Ähnliches. Bestätigt wird
    /// nur, was allein „OK" anbietet. Auf Fragen gibt es keine sichere Antwort.
    ///
    /// - Returns: ob gerade ein Dialog im Weg ist
    private func answerDialogs(_ notice: (String) -> Void) throws -> Bool {
        guard let dialog = dialogs().first else {
            questionSince = nil

            return false
        }

        let buttons = buttons(dialog)
        let message = dialog.controls().first { $0.role == kAXStaticTextRole && !$0.text(kAXValueAttribute).isEmpty }?.text(kAXValueAttribute) ?? dialog.title

        if buttons.count == 1, buttons[0].title == "OK" {
            notice(message)
            buttons[0].press()
            Thread.sleep(forTimeInterval: 0.5)
        } else if buttons.count > 1 {
            questionSince = questionSince ?? Date()

            if let since = questionSince, Date().timeIntervalSince(since) > 5 {
                cancel(dialog)

                throw Failure("Logic hat etwas gefragt, das nur du beantworten kannst: \(message)")
            }
        }

        return true
    }

    private var before: NSRunningApplication?
    private var questionSince: Date?

    /// „Nicht sichern". Findet sich der Knopf nicht, sichert Logic eben die
    /// Kopie, die ohnehin gleich gelöscht wird.
    private func discard(_ question: Element) {
        (buttons(question).first { words.discard.contains($0.title) } ?? question.element(kAXDefaultButtonAttribute) ?? buttons(question).first)?.press()
        Thread.sleep(forTimeInterval: 0.5)
    }

    // MARK: - Datei

    /// Wo Logic die Datei ablegt, entscheidet es selbst. Der einmalige Name
    /// verrät sie.
    private func waitForFile(_ notice: (String) -> Void) throws -> URL {
        var file: URL?
        var size = -1
        var steady = 0
        var changed = Date()
        var nudged = Date.distantPast

        while true {
            try checkAlive()
            file = file ?? openFile() ?? usualPlace()

            let now = file.map(self.size) ?? -1

            if now != size {
                size = now
                steady = 0
                changed = Date()
            } else {
                steady += 1
            }

            // Beim Normalisieren schreibt Logic die Datei noch einmal neu. Erst
            // wenn das Menü wieder frei ist, ist es wirklich fertig.
            if let file, size > 0, steady >= 3 {
                if menuItem(words.bounce)?.isEnabled == true, dialogs().isEmpty { return file }

                let blocked = try answerDialogs(notice)

                // Auch danach prüft Logic seine Menüs im Hintergrund nicht
                // immer. Solange es noch schreibt, bleibt es dort.
                if !blocked, Date().timeIntervalSince(nudged) > 10, openFile() == nil {
                    comeForward()
                    let isFinished = canBounce(within: 4) && dialogs().isEmpty && self.size(file) == size
                    stepBack()

                    if isFinished { return file }

                    nudged = Date()
                }
            }

            guard Date().timeIntervalSince(changed) < Self.stall else {
                throw Failure(file == nil ? "Logic hat keine Audiodatei geschrieben." : "Der Bounce ist stehengeblieben.")
            }

            Thread.sleep(forTimeInterval: 0.7)
        }
    }

    private func size(_ file: URL) -> Int {
        (try? FileManager.default.attributesOfItem(atPath: file.path)[.size] as? Int) ?? -1
    }

    private func openFile() -> URL? {
        let list = Process()
        let output = Pipe()
        list.executableURL = URL(fileURLWithPath: "/usr/sbin/lsof")
        list.arguments = ["-nP", "-p", String(process), "-Fn"]
        list.environment = ["LC_ALL": "en_US.UTF-8"]
        list.standardOutput = output
        list.standardError = FileHandle.nullDevice

        guard (try? list.run()) != nil else { return nil }

        let text = String(decoding: output.fileHandleForReading.readDataToEndOfFile(), as: UTF8.self)
        list.waitUntilExit()

        return text.split(separator: "\n")
            .map { String($0.dropFirst()) }
            .first { isBounce(URL(fileURLWithPath: $0)) }
            .map { URL(fileURLWithPath: $0) }
    }

    /// Für Bounces, die schneller fertig sind, als man nachsehen kann.
    private func usualPlace() -> URL? {
        let music = FileManager.default.homeDirectoryForCurrentUser.appendingPathComponent("Music/Logic")
        let own = document.deletingLastPathComponent()

        for folder in [own, own.appendingPathComponent("Bounces"), music, music.appendingPathComponent("Bounces")] {
            let files = (try? FileManager.default.contentsOfDirectory(at: folder, includingPropertiesForKeys: nil)) ?? []

            if let found = files.first(where: isBounce) { return found }
        }

        return nil
    }

    private func isBounce(_ file: URL) -> Bool {
        file.lastPathComponent.hasPrefix(name) && ["aif", "aiff", "wav", "caf"].contains(file.pathExtension.lowercased())
    }
}

/// Die Beschriftungen, die gebraucht werden, in allen Sprachen von Logic.
struct Words {
    let bounce: Set<String>
    let save: Set<String>
    let close: Set<String>
    let cancel: Set<String>
    let discard: Set<String>

    init(_ application: URL?) {
        let resources = application?.appendingPathComponent("Contents/Frameworks/Logic.framework/Resources").resolvingSymlinksInPath()
        let folders = resources.flatMap { try? FileManager.default.contentsOfDirectory(at: $0, includingPropertiesForKeys: nil) } ?? []
        let tables = folders.filter { $0.pathExtension == "lproj" }
            .compactMap { NSDictionary(contentsOf: $0.appendingPathComponent("Localizable.strings")) as? [String: Any] }

        // Falls die Datei einmal woanders liegt, geht es wenigstens auf
        // Deutsch und Englisch weiter.
        func all(_ key: String, _ german: String) -> Set<String> {
            Set((tables.compactMap { $0[key] as? String } + [key, german]).map(\.plain))
        }

        bounce = all("Project or Section…", "Projekt oder Abschnitt …")
        save = all("Bounce", "Bouncen")
        close = all("Close Project", "Projekt schließen")
        cancel = all("Cancel", "Abbrechen")
        discard = all("Don’t Save", "Nicht sichern")
    }
}

extension String {
    /// Apple setzt vor „…" mal ein normales, mal ein geschütztes Leerzeichen.
    var plain: String {
        replacingOccurrences(of: "[\\u00a0\\u202f]", with: " ", options: .regularExpression)
    }
}

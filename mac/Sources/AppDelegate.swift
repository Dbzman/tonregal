import AppKit
import Foundation
import ServiceManagement

final class AppDelegate: NSObject, NSApplicationDelegate {
    private var statusItem: NSStatusItem!
    private var zustand = Zustand()
    private var watcher: Watcher?
    private var takt: Timer?
    private var kopplung: (id: Int, code: String)?

    /// NotificationCenter gibt Marken zurück, die am Leben bleiben müssen —
    /// sonst wird die Beobachtung sofort wieder abgeräumt.
    private var beobachter: [NSObjectProtocol] = []

    /// Nur solange Logic läuft, und dann gemächlich — der Dateiwächter
    /// meldet das Wichtige sofort.
    private let taktSekunden: TimeInterval = 20
    private let ruheSekunden: TimeInterval = 60

    func applicationDidFinishLaunching(_ notification: Notification) {
        statusItem = NSStatusBar.system.statusItem(withLength: NSStatusItem.variableLength)
        statusItem.menu = NSMenu()

        beobachteLogic()

        watcher = Watcher { [weak self] in
            DispatchQueue.main.async { self?.pruefen(melden: true) }
        }

        if zustand.config.isPaired {
            watcher?.start(pfad: zustand.config.archiveRoot)
        }

        Protokoll.schreibe("gestartet, Server \(zustand.config.server), verbunden: \(zustand.config.isPaired)")
        zustand.syncthingID = Syncthing.geräteID()
        pruefen(melden: zustand.config.isPaired)
        taktAnpassen()
        menueBauen()
    }

    func applicationWillTerminate(_ notification: Notification) {
        watcher?.stop()
        takt?.invalidate()

        // Lieber ein laufender Sync als ein Ordner, den niemand mehr freigibt.
        if let ordner = zustand.config.syncthingFolder,
           Pausensteuerung.markierungGesetzt(fuer: ordner) {
            Syncthing.setzePausiert(ordner: ordner, false)
            Pausensteuerung.entferneMarkierung()
            Protokoll.schreibe("beim Beenden: Ordner \(ordner) freigegeben")
        }
    }

    /// logicarchive://open?path=... — der Klick aus dem Browser.
    func application(_ application: NSApplication, open urls: [URL]) {
        for url in urls where url.scheme == "logicarchive" && url.host == "open" {
            guard let pfad = URLComponents(url: url, resolvingAgainstBaseURL: false)?
                .queryItems?.first(where: { $0.name == "path" })?.value
            else { continue }

            let ganz = (zustand.config.archiveRoot as NSString).appendingPathComponent(pfad)

            guard FileManager.default.fileExists(atPath: ganz) else {
                hinweis("Projekt nicht gefunden", ganz)
                continue
            }

            NSWorkspace.shared.open(
                [URL(fileURLWithPath: ganz)],
                withApplicationAt: URL(fileURLWithPath: "/Applications/Logic Pro.app"),
                configuration: NSWorkspace.OpenConfiguration()
            )
        }
    }

    // MARK: - Ereignisse statt Takt

    private func beobachteLogic() {
        let zentrale = NSWorkspace.shared.notificationCenter

        for (name, verzögerung) in [
            (NSWorkspace.didLaunchApplicationNotification, 4.0),
            (NSWorkspace.didTerminateApplicationNotification, 0.5),
        ] {
            let marke = zentrale.addObserver(forName: name, object: nil, queue: .main) { [weak self] mitteilung in
                guard let app = mitteilung.userInfo?[NSWorkspace.applicationUserInfoKey] as? NSRunningApplication,
                      app.localizedName == Logic.prozessName
                else { return }

                DispatchQueue.main.asyncAfter(deadline: .now() + verzögerung) {
                    self?.pruefen(melden: true)
                    self?.taktAnpassen()
                }
            }

            beobachter.append(marke)
        }
    }

    private func taktAnpassen() {
        takt?.invalidate()
        takt = nil

        guard zustand.config.isPaired else { return }

        // Während gearbeitet wird häufiger, sonst selten. Der langsame Takt
        // ist das Netz unter den Ereignissen: Geht eines verloren, steht die
        // Anzeige höchstens eine Minute falsch.
        let abstand = zustand.logicLäuft ? taktSekunden : ruheSekunden

        takt = Timer.scheduledTimer(withTimeInterval: abstand, repeats: true) { [weak self] _ in
            guard let self else { return }

            let liefVorher = self.zustand.logicLäuft
            self.pruefen(melden: true)

            if liefVorher != self.zustand.logicLäuft { self.taktAnpassen() }
        }
    }

    // MARK: - Nachsehen und melden

    private func pruefen(melden: Bool) {
        zustand.logicLäuft = Logic.läuft
        let geteilt = Logic.aufgeteilt(unterhalb: zustand.config.archiveRoot)
        zustand.offeneProjekte = geteilt.imArchiv
        zustand.offeneFremde = geteilt.woanders

        Syncthing.läuft { [weak self] läuft in
            DispatchQueue.main.async {
                self?.zustand.syncthingLäuft = läuft
                self?.menueBauen()
            }
        }

        zustand.vorbereitung = Vorbereitung.stIgnoreEinbinden(unterhalb: zustand.config.archiveRoot)
        switch zustand.vorbereitung {
        case .angelegt:
            Protokoll.schreibe("Ignorierliste eingebunden")
        case .zurückgenommen:
            Protokoll.schreibe("ACHTUNG: .stignore-shared ist verschwunden, "
                + "Einbindung entfernt, damit der Ordner nicht stillsteht")
        default:
            break
        }

        pausierungNachfuehren()

        Protokoll.schreibe("geprüft: Logic \(zustand.logicLäuft ? "läuft" : "aus"), "
            + "offen \(zustand.offeneProjekte.count), außerhalb \(zustand.offeneFremde)")

        guard melden, zustand.config.isPaired else {
            menueBauen()
            return
        }

        Server.melden(
            config: zustand.config,
            offen: zustand.offeneProjekte,
            syncthingID: zustand.syncthingID
        ) { [weak self] ergebnis in
            DispatchQueue.main.async {
                guard let self else { return }

                switch ergebnis {
                case .success(let meldung):
                    self.zustand.letzteMeldung = meldung
                    self.zustand.letzterFehler = nil
                    Protokoll.schreibe("gemeldet \(meldung.gemeldet), erkannt \(meldung.erkannt)")
                case .failure(let fehler):
                    self.zustand.letzterFehler = fehler.localizedDescription
                    Protokoll.schreibe("FEHLER \(fehler)")
                }

                self.menueBauen()
            }
        }
    }

    /// Hält den Musikordner an, solange ein Archivprojekt offen ist — und
    /// gibt ihn wieder frei, sobald keines mehr offen ist. Entscheidend ist
    /// nicht, ob Logic läuft, sondern ob ein Projekt AUS DEM ARCHIV offen ist:
    /// Arbeitet jemand an etwas außerhalb, muss der Sync nicht warten.
    private func pausierungNachfuehren() {
        guard let ordner = zustand.config.syncthingFolder else {
            zustand.syncPausiert = nil
            return
        }

        let offen = !zustand.offeneProjekte.isEmpty

        DispatchQueue.global(qos: .utility).async { [weak self] in
            guard let ist = Syncthing.pausiert(ordner: ordner) else {
                DispatchQueue.main.async { self?.zustand.syncPausiert = nil }
                return
            }

            let aktion = Pausensteuerung.entscheide(
                projektOffen: offen,
                istPausiert: ist,
                vonUns: Pausensteuerung.markierungGesetzt(fuer: ordner)
            )

            var neuerStand = ist

            switch aktion {
            case .anhalten:
                if Syncthing.setzePausiert(ordner: ordner, true) {
                    Pausensteuerung.setzeMarkierung(fuer: ordner)
                    neuerStand = true
                    Protokoll.schreibe("Ordner \(ordner) angehalten, Projekt offen")
                }

            case .freigeben:
                if Syncthing.setzePausiert(ordner: ordner, false) {
                    Pausensteuerung.entferneMarkierung()
                    neuerStand = false
                    Protokoll.schreibe("Ordner \(ordner) freigegeben")
                }

            case .markierungAufraeumen:
                Pausensteuerung.entferneMarkierung()

            case .fremdePauseInRuheLassen:
                Protokoll.schreibe("Ordner \(ordner) ist pausiert, aber nicht von uns — unangetastet")

            case .nichtsTun:
                break
            }

            DispatchQueue.main.async {
                self?.zustand.syncPausiert = neuerStand
                self?.zustand.fremdePause = (aktion == .fremdePauseInRuheLassen)
                self?.menueBauen()
            }
        }
    }

    // MARK: - Menü

    private func menueBauen() {
        let symbol = zustand.inOrdnung
            ? (zustand.offeneProjekte.isEmpty ? "music.note.list" : "waveform")
            : "exclamationmark.triangle"

        statusItem.button?.image = NSImage(
            systemSymbolName: symbol,
            accessibilityDescription: "Logic-Archiv"
        )
        statusItem.button?.title = zustand.offeneProjekte.isEmpty
            ? ""
            : " \(zustand.offeneProjekte.count)"

        let menü = NSMenu()
        menü.addItem(kopf("Logic-Archiv — \(zustand.kurzfassung)"))
        menü.addItem(.separator())

        // Logic
        if !zustand.logicLäuft {
            menü.addItem(zeile("Logic läuft nicht"))
        } else if zustand.offeneProjekte.isEmpty {
            if zustand.offeneFremde > 0 {
                let was = zustand.offeneFremde == 1 ? "ein Projekt" : "\(zustand.offeneFremde) Projekte"
                menü.addItem(zeile("Logic hat \(was) offen — außerhalb des Archivs"))
            } else {
                menü.addItem(zeile("Logic läuft, nichts offen"))
            }
        } else {
            menü.addItem(kopf("Offen"))
            for pfad in zustand.offeneProjekte {
                menü.addItem(zeile("   " + zustand.projektName(pfad)))
            }
        }

        menü.addItem(.separator())

        // Server
        if let meldung = zustand.letzteMeldung {
            let alter = Int(Date().timeIntervalSince(meldung.zeitpunkt))
            menü.addItem(zeile("Server: vor \(alter) s"))
            if let benutzer = meldung.benutzer, let gerät = meldung.gerät {
                menü.addItem(zeile("   meldet als \(benutzer) · \(gerät)"))
            }
            if !meldung.unbekannt.isEmpty {
                menü.addItem(zeile("   dem Server unbekannt: \(meldung.unbekannt.count)"))
            }
            if meldung.wurzelPasst == false {
                menü.addItem(zeile("   anderer Archivordner als beim Server"))
            }
        } else if let fehler = zustand.letzterFehler {
            menü.addItem(zeile("Server: \(fehler)"))
        } else {
            menü.addItem(zeile("Server: noch nichts gemeldet"))
        }

        // Syncthing
        menü.addItem(zeile("Syncthing: " + (zustand.syncthingLäuft ? "läuft" : "nicht erreichbar")))
        if let hinweis = zustand.vorbereitung.text {
            menü.addItem(zeile("   " + hinweis))
        }
        if zustand.fremdePause {
            menü.addItem(zeile("   Musikordner von Hand pausiert — nicht von mir"))
        } else if zustand.syncPausiert == true {
            menü.addItem(zeile("   Musikordner angehalten, weil ein Projekt offen ist"))
        }
        if let id = zustand.syncthingID {
            let bekannt = zustand.letzteMeldung?.syncthingBekannt ?? false
            menü.addItem(zeile("   \(id)" + (bekannt ? "" : " · dem Server noch unbekannt")))
        }

        menü.addItem(.separator())

        if zustand.config.isPaired {
            menü.addItem(knopf("Jetzt melden", #selector(jetztMelden)))
            menü.addItem(knopf("Archiv im Browser öffnen", #selector(archivÖffnen)))
        } else if let kopplung {
            menü.addItem(kopf("Code: \(kopplung.code)"))
            menü.addItem(zeile("   im Browser bestätigen"))
        } else {
            menü.addItem(knopf("Diesen Rechner verbinden …", #selector(verbinden)))
        }

        let start = knopf("Beim Anmelden starten", #selector(autostartUmschalten))
        start.state = autostartAn ? .on : .off
        menü.addItem(start)

        menü.addItem(.separator())
        menü.addItem(knopf("Beenden", #selector(beenden)))

        statusItem.menu = menü
    }

    private func kopf(_ text: String) -> NSMenuItem {
        let eintrag = NSMenuItem(title: text, action: nil, keyEquivalent: "")
        eintrag.attributedTitle = NSAttributedString(
            string: text,
            attributes: [.font: NSFont.menuBarFont(ofSize: NSFont.smallSystemFontSize)]
        )
        eintrag.isEnabled = false
        return eintrag
    }

    private func zeile(_ text: String) -> NSMenuItem {
        let eintrag = NSMenuItem(title: text, action: nil, keyEquivalent: "")
        eintrag.isEnabled = false
        return eintrag
    }

    private func knopf(_ text: String, _ aktion: Selector) -> NSMenuItem {
        let eintrag = NSMenuItem(title: text, action: aktion, keyEquivalent: "")
        eintrag.target = self
        return eintrag
    }

    // MARK: - Aktionen

    @objc private func jetztMelden() { pruefen(melden: true) }

    @objc private func archivÖffnen() {
        guard let url = URL(string: zustand.config.server + "/admin") else { return }
        NSWorkspace.shared.open(url)
    }

    @objc private func beenden() { NSApp.terminate(nil) }

    @objc private func verbinden() {
        let name = Host.current().localizedName ?? "Mac"

        Server.kopplungStarten(config: zustand.config, name: name) { [weak self] ergebnis in
            DispatchQueue.main.async {
                guard let self else { return }

                switch ergebnis {
                case .failure(let fehler):
                    self.hinweis("Verbinden gescheitert", fehler.localizedDescription)
                case .success(let (id, code, seite)):
                    self.kopplung = (id, code)
                    self.menueBauen()
                    if let url = URL(string: seite) { NSWorkspace.shared.open(url) }
                    self.aufBestätigungWarten(id: id, versuche: 90)
                }
            }
        }
    }

    private func aufBestätigungWarten(id: Int, versuche: Int) {
        guard versuche > 0 else {
            kopplung = nil
            hinweis("Keine Bestätigung", "Versuch es nochmal.")
            menueBauen()
            return
        }

        Server.kopplungAbholen(config: zustand.config, id: id) { [weak self] ergebnis in
            DispatchQueue.main.async {
                guard let self else { return }

                switch ergebnis {
                case .failure(let fehler):
                    self.kopplung = nil
                    self.hinweis("Verbinden gescheitert", fehler.localizedDescription)
                    self.menueBauen()

                case .success(.some(let token)):
                    self.kopplung = nil
                    self.zustand.config.token = token
                    self.zustand.config.save()
                    self.watcher?.start(pfad: self.zustand.config.archiveRoot)
                    self.pruefen(melden: true)
                    self.taktAnpassen()

                case .success(.none):
                    DispatchQueue.main.asyncAfter(deadline: .now() + 2) {
                        self.aufBestätigungWarten(id: id, versuche: versuche - 1)
                    }
                }
            }
        }
    }

    private var autostartAn: Bool {
        SMAppService.mainApp.status == .enabled
    }

    @objc private func autostartUmschalten() {
        do {
            if autostartAn {
                try SMAppService.mainApp.unregister()
            } else {
                try SMAppService.mainApp.register()
            }
        } catch {
            hinweis("Autostart", error.localizedDescription)
        }

        menueBauen()
    }

    private func hinweis(_ titel: String, _ text: String) {
        let feld = NSAlert()
        feld.messageText = titel
        feld.informativeText = text
        feld.alertStyle = .warning
        feld.runModal()
    }
}

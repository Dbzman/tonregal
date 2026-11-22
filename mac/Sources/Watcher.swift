import Foundation

/// Horcht auf Schreibvorgänge im Archiv. Logic schreibt beim Arbeiten
/// ständig — Undo-Daten, Autosave, Backups. Das ist das Signal, um
/// nachzusehen, statt im Takt zu fragen.
final class Watcher {
    private var stream: FSEventStreamRef?
    private let beiÄnderung: () -> Void
    private var entprellung: DispatchWorkItem?

    init(beiÄnderung: @escaping () -> Void) {
        self.beiÄnderung = beiÄnderung
    }

    func start(pfad: String) {
        stop()

        guard FileManager.default.fileExists(atPath: pfad) else { return }

        var kontext = FSEventStreamContext(
            version: 0,
            info: Unmanaged.passUnretained(self).toOpaque(),
            retain: nil,
            release: nil,
            copyDescription: nil
        )

        let rückruf: FSEventStreamCallback = { _, info, _, _, _, _ in
            guard let info else { return }
            Unmanaged<Watcher>.fromOpaque(info).takeUnretainedValue().gemeldet()
        }

        guard let neu = FSEventStreamCreate(
            kCFAllocatorDefault,
            rückruf,
            &kontext,
            [pfad] as CFArray,
            FSEventStreamEventId(kFSEventStreamEventIdSinceNow),
            2.0,
            FSEventStreamCreateFlags(kFSEventStreamCreateFlagNoDefer | kFSEventStreamCreateFlagFileEvents)
        ) else { return }

        FSEventStreamSetDispatchQueue(neu, DispatchQueue.global(qos: .utility))
        FSEventStreamStart(neu)
        stream = neu
    }

    func stop() {
        guard let stream else { return }
        FSEventStreamStop(stream)
        FSEventStreamInvalidate(stream)
        FSEventStreamRelease(stream)
        self.stream = nil
    }

    /// Ein Speichervorgang löst dutzende Ereignisse aus — einmal reicht.
    private func gemeldet() {
        entprellung?.cancel()

        let arbeit = DispatchWorkItem { [weak self] in self?.beiÄnderung() }
        entprellung = arbeit

        DispatchQueue.main.asyncAfter(deadline: .now() + 3, execute: arbeit)
    }

    deinit { stop() }
}

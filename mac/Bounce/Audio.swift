import AVFoundation

enum Audio {
    /// Leiser als das gilt als Stille: −60 dB.
    private static let silence: Float = 0.001

    /// Logic bounct bis zum eingestellten Projektende, oft minutenlang Stille.
    /// Die fällt weg, der Rest wird eine kleine M4A-Datei.
    static func finish(_ source: URL, to target: URL, workspace: URL) throws {
        let input: AVAudioFile

        do {
            input = try AVAudioFile(forReading: source)
        } catch {
            throw Failure("Der Bounce ließ sich nicht lesen.")
        }

        let last = try lastAudibleFrame(input)

        guard last > 0 else {
            throw Failure("Der Bounce ist stumm. Vermutlich fehlen Instrumente oder Audiodateien.")
        }

        let end = min(input.length, last + AVAudioFramePosition(input.processingFormat.sampleRate / 2))
        let cut = workspace.appendingPathComponent("geschnitten.caf")
        let encoded = workspace.appendingPathComponent("fertig.m4a")

        defer {
            try? FileManager.default.removeItem(at: cut)
            try? FileManager.default.removeItem(at: encoded)
        }

        try write(input, until: end, to: cut)
        try encode(cut, to: encoded)

        do {
            try FileManager.default.createDirectory(at: target.deletingLastPathComponent(), withIntermediateDirectories: true)
            // Überschreibt nie: Liegt dort schon etwas, bleibt es liegen.
            try FileManager.default.copyItem(at: encoded, to: target)
        } catch {
            throw Failure("Der Bounce ließ sich nicht im Ordner „\(target.deletingLastPathComponent().lastPathComponent)“ ablegen.")
        }
    }

    private static func lastAudibleFrame(_ file: AVAudioFile) throws -> AVAudioFramePosition {
        var last: AVAudioFramePosition = 0

        try eachBlock(file, until: file.length) { buffer, start in
            guard let channels = buffer.floatChannelData else { return }

            for channel in 0..<Int(buffer.format.channelCount) {
                for frame in stride(from: Int(buffer.frameLength) - 1, through: 0, by: -1) where abs(channels[channel][frame]) > silence {
                    last = max(last, start + AVAudioFramePosition(frame) + 1)
                    break
                }
            }
        }

        return last
    }

    private static func write(_ input: AVAudioFile, until end: AVAudioFramePosition, to url: URL) throws {
        let output = try AVAudioFile(forWriting: url, settings: input.processingFormat.settings)

        try eachBlock(input, until: end) { buffer, _ in try output.write(from: buffer) }
    }

    private static func eachBlock(_ file: AVAudioFile, until end: AVAudioFramePosition, _ body: (AVAudioPCMBuffer, AVAudioFramePosition) throws -> Void) throws {
        guard let buffer = AVAudioPCMBuffer(pcmFormat: file.processingFormat, frameCapacity: 1 << 17) else {
            throw Failure("Der Bounce ließ sich nicht lesen.")
        }

        file.framePosition = 0

        while file.framePosition < end {
            let start = file.framePosition
            try file.read(into: buffer, frameCount: AVAudioFrameCount(min(AVAudioFramePosition(buffer.frameCapacity), end - start)))

            guard buffer.frameLength > 0 else { return }

            try body(buffer, start)
        }
    }

    private static func encode(_ source: URL, to target: URL) throws {
        let process = Process()
        process.executableURL = URL(fileURLWithPath: "/usr/bin/afconvert")
        process.arguments = ["-f", "m4af", "-d", "aac@44100", "-b", "192000", source.path, target.path]
        try process.run()
        process.waitUntilExit()

        guard process.terminationStatus == 0 else {
            throw Failure("Der Bounce ließ sich nicht umwandeln.")
        }
    }
}

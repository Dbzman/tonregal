import Foundation

/// Was der Server auf eine Meldung antwortet — genug für die Menüleiste,
/// ohne weitere Abfragen.
struct Meldung {
    var gemeldet = 0
    var erkannt = 0
    var offen: [String] = []
    var unbekannt: [String] = []
    var gerät: String?
    var benutzer: String?
    var syncthingBekannt = false
    var wurzelPasst: Bool?
    var zeitpunkt = Date()

    init() {}

    init?(json: [String: Any]) {
        gemeldet = json["gemeldet"] as? Int ?? 0
        erkannt = json["erkannt"] as? Int ?? 0
        offen = json["offen"] as? [String] ?? []
        unbekannt = json["unbekannt"] as? [String] ?? []
        gerät = json["gerät"] as? String
        benutzer = json["benutzer"] as? String
        syncthingBekannt = json["syncthing_bekannt"] as? Bool ?? false
        wurzelPasst = json["wurzel_passt"] as? Bool
    }
}

enum Server {
    /// Meldet die offenen Projekte und gibt die Antwort zurück.
    static func melden(
        config: Config,
        offen: [String],
        syncthingID: String?,
        fertig: @escaping (Result<Meldung, Error>) -> Void
    ) {
        guard let token = config.token,
              let url = URL(string: "\(config.server)/api/agent/report")
        else {
            fertig(.failure(Fehler.nichtVerbunden))
            return
        }

        var nutzlast: [String: Any] = [
            "open": offen,
            "archive_root": config.archiveRoot,
        ]
        if let syncthingID { nutzlast["syncthing_device"] = syncthingID }

        schicke(url: url, token: token, körper: nutzlast) { ergebnis in
            fertig(ergebnis.flatMap { json in
                Meldung(json: json).map { .success($0) } ?? .failure(Fehler.antwortUnklar)
            })
        }
    }

    // MARK: - Kopplung

    static func kopplungStarten(
        config: Config,
        name: String,
        fertig: @escaping (Result<(id: Int, code: String, url: String), Error>) -> Void
    ) {
        guard let url = URL(string: "\(config.server)/api/pair/start") else {
            fertig(.failure(Fehler.antwortUnklar))
            return
        }

        schicke(url: url, token: nil, körper: ["name": name, "platform": "macos"]) { ergebnis in
            fertig(ergebnis.flatMap { json in
                guard let id = json["pairing_id"] as? Int,
                      let code = json["code"] as? String,
                      let seite = json["url"] as? String
                else { return .failure(Fehler.antwortUnklar) }

                return .success((id, code, seite))
            })
        }
    }

    static func kopplungAbholen(
        config: Config,
        id: Int,
        fertig: @escaping (Result<String?, Error>) -> Void
    ) {
        guard let url = URL(string: "\(config.server)/api/pair/poll") else {
            fertig(.failure(Fehler.antwortUnklar))
            return
        }

        schicke(url: url, token: nil, körper: ["pairing_id": id], erlaubteCodes: [200, 202, 410]) { ergebnis in
            fertig(ergebnis.flatMap { json in
                switch json["status"] as? String {
                case "verbunden": return .success(json["token"] as? String)
                case "wartet": return .success(nil)
                case "abgelaufen": return .failure(Fehler.abgelaufen)
                default: return .failure(Fehler.antwortUnklar)
                }
            })
        }
    }

    // MARK: - Innereien

    private static func schicke(
        url: URL,
        token: String?,
        körper: [String: Any],
        erlaubteCodes: Set<Int> = [200, 201],
        fertig: @escaping (Result<[String: Any], Error>) -> Void
    ) {
        var anfrage = URLRequest(url: url)
        anfrage.httpMethod = "POST"
        anfrage.timeoutInterval = 10
        anfrage.setValue("application/json", forHTTPHeaderField: "Content-Type")
        anfrage.setValue("application/json", forHTTPHeaderField: "Accept")
        if let token { anfrage.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization") }
        anfrage.httpBody = try? JSONSerialization.data(withJSONObject: körper)

        URLSession.shared.dataTask(with: anfrage) { daten, antwort, fehler in
            if let fehler {
                fertig(.failure(fehler))
                return
            }

            let code = (antwort as? HTTPURLResponse)?.statusCode ?? 0

            guard erlaubteCodes.contains(code) else {
                fertig(.failure(code == 401 ? Fehler.nichtVerbunden : Fehler.serverCode(code)))
                return
            }

            guard let daten,
                  let json = try? JSONSerialization.jsonObject(with: daten) as? [String: Any]
            else {
                fertig(.failure(Fehler.antwortUnklar))
                return
            }

            fertig(.success(json))
        }.resume()
    }

    enum Fehler: LocalizedError {
        case nichtVerbunden
        case antwortUnklar
        case abgelaufen
        case serverCode(Int)

        var errorDescription: String? {
            switch self {
            case .nichtVerbunden: return "nicht verbunden"
            case .antwortUnklar: return "unklare Antwort"
            case .abgelaufen: return "Code abgelaufen"
            case .serverCode(let code): return "Server antwortet \(code)"
            }
        }
    }
}

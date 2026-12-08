import Foundation

struct JobStatusEvent: Decodable {
    let type: String
    let pending: Bool?
    static func decode(_ line: String) throws -> JobStatusEvent? {
        guard line.hasPrefix("data: ") else { return nil }
        guard line.utf8.count <= 65_536 else { throw URLError(.dataLengthExceedsMaximum) }
        return try JSONDecoder().decode(Self.self, from: Data(line.dropFirst(6).utf8))
    }
}

// Owned by a visible screen's cancellable task, never by the application root.
@MainActor final class JobStatusStream {
    private let makeSession: () -> URLSession
    init(makeSession: (() -> URLSession)? = nil) {
        self.makeSession = makeSession ?? {
            let configuration = URLSessionConfiguration.ephemeral
            configuration.urlCache = nil
            configuration.timeoutIntervalForRequest = 45
            configuration.timeoutIntervalForResource = 330
            return URLSession(configuration: configuration, delegate: NoPairingRedirects(), delegateQueue: nil)
        }
    }
    static func request(_ credential: DeviceCredential, action: String, id: String? = nil, ids: [String] = []) throws -> URLRequest {
        guard credential.server.scheme == "https" else { throw URLError(.secureConnectionFailed) }
        var parts = URLComponents(url: credential.server.appendingPathComponent("api.php"), resolvingAgainstBaseURL: false)!
        parts.queryItems = [URLQueryItem(name: "action", value: action)]
        if let id { parts.queryItems?.append(URLQueryItem(name: "id", value: id)) }
        if !ids.isEmpty { parts.queryItems?.append(URLQueryItem(name: "ids", value: ids.sorted().joined(separator: ","))) }
        var request = URLRequest(url: parts.url!, cachePolicy: .reloadIgnoringLocalCacheData)
        request.setValue("Bearer \(credential.token)", forHTTPHeaderField: "Authorization")
        request.setValue("text/event-stream", forHTTPHeaderField: "Accept")
        return request
    }
    func watch(_ credential: DeviceCredential, action: String, id: String? = nil, ids: [String] = [], changed: () async -> Void) async {
        var backoff = 1.0
        while !Task.isCancelled {
            let session = makeSession()
            defer { session.invalidateAndCancel() }
            do {
                let request = try Self.request(credential, action: action, id: id, ids: ids)
                let completed = try await withTaskCancellationHandler {
                    let (bytes, response) = try await session.bytes(for: request)
                    guard let http = response as? HTTPURLResponse else { throw URLError(.badServerResponse) }
                    if http.statusCode == 401 || http.statusCode == 403 { throw URLError(.userAuthenticationRequired) }
                    guard http.statusCode == 200, http.mimeType == "text/event-stream" else { throw URLError(.badServerResponse) }
                    for try await line in bytes.lines {
                        try Task.checkCancellation()
                        guard let event = try JobStatusEvent.decode(line) else { continue }
                        switch event.type {
                        case "snapshot", "changed":
                            backoff = 1
                            await changed()
                            try Task.checkCancellation()
                            if event.pending == false { return true }
                        case "denied": throw URLError(.userAuthenticationRequired)
                        case "reconnect": return false
                        default: throw URLError(.badServerResponse)
                        }
                    }
                    return false
                } onCancel: { session.invalidateAndCancel() }
                if completed { return }
            } catch {
                if Task.isCancelled { return }
                if (error as? URLError)?.code == .userAuthenticationRequired { await changed(); return }
                if (error as? URLError)?.code == .secureConnectionFailed { return }
            }
            session.invalidateAndCancel()
            do { try await Task.sleep(for: .seconds(backoff + Double.random(in: 0...0.5))) }
            catch { return }
            backoff = min(30, backoff * 2)
        }
    }
}

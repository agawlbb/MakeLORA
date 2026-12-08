import Foundation
import Combine

@MainActor protocol ServerEventSocket: AnyObject {
    func receive() async throws -> Data
    func close()
}

@MainActor private final class NativeServerEventSocket: ServerEventSocket {
    private let task: URLSessionWebSocketTask
    init(session: URLSession, request: URLRequest) {
        task = session.webSocketTask(with: request)
        task.maximumMessageSize = 4096
        task.resume()
    }
    func receive() async throws -> Data {
        let task = task
        return try await withTaskCancellationHandler {
            do {
                switch try await task.receive() {
                case .data(let data): return data
                case .string(let text): return Data(text.utf8)
                @unknown default: throw URLError(.cannotParseResponse)
                }
            } catch {
                let status = (task.response as? HTTPURLResponse)?.statusCode
                if status == 401 || status == 403 || task.closeCode == .policyViolation { throw URLError(.userAuthenticationRequired) }
                throw error
            }
        } onCancel: { task.cancel(with: .goingAway, reason: nil) }
    }
    func close() { task.cancel(with: .goingAway, reason: nil) }
}

@MainActor final class ServerEventStore: ObservableObject {
    @Published private(set) var galleryRevision = 0
    @Published private(set) var datasetRevision = 0
    @Published private(set) var reconnecting = false
    @Published private(set) var accessDenied = false
    private let connect: (URLRequest) -> any ServerEventSocket
    private var socket: (any ServerEventSocket)?
    private var epoch = UUID()

    init(connect: ((URLRequest) -> any ServerEventSocket)? = nil) {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.urlCache = nil
        let session = URLSession(configuration: configuration, delegate: NoPairingRedirects(), delegateQueue: nil)
        self.connect = connect ?? { NativeServerEventSocket(session: session, request: $0) }
    }
    static func request(_ credential: DeviceCredential) throws -> URLRequest {
        var parts = URLComponents(url: credential.server.appendingPathComponent("events"), resolvingAgainstBaseURL: false)
        guard parts?.scheme == "https" else { throw URLError(.secureConnectionFailed) }
        parts?.scheme = "wss"
        guard let url = parts?.url else { throw URLError(.badURL) }
        var request = URLRequest(url: url, cachePolicy: .reloadIgnoringLocalCacheData)
        request.setValue("Bearer \(credential.token)", forHTTPHeaderField: "Authorization")
        return request
    }
    func stop() {
        epoch = UUID(); socket?.close(); socket = nil; reconnecting = false
    }
    func watch(_ credential: DeviceCredential?) async {
        stop()
        accessDenied = false
        guard let credential else { return }
        let current = epoch
        var backoff = 1.0
        defer { if current == epoch { socket?.close(); socket = nil; reconnecting = false } }
        while !Task.isCancelled && current == epoch {
            do {
                let connection = connect(try Self.request(credential))
                socket = connection
                while !Task.isCancelled && current == epoch {
                    let data = try await connection.receive()
                    try Task.checkCancellation()
                    guard current == epoch else { return }
                    try accept(data)
                    reconnecting = false; backoff = 1
                }
            } catch {
                guard !Task.isCancelled, current == epoch else { return }
                if (error as? URLError)?.code == .userAuthenticationRequired { accessDenied = true; return }
                socket?.close(); socket = nil; reconnecting = true
                do { try await Task.sleep(for: .seconds(backoff + Double.random(in: 0...0.5))) }
                catch { return }
                backoff = min(60, backoff * 2)
            }
        }
    }
    private func accept(_ data: Data) throws {
        struct Event: Decodable { let type: String; let topics: [String]? }
        guard data.count <= 4096 else { throw URLError(.dataLengthExceedsMaximum) }
        let event = try JSONDecoder().decode(Event.self, from: data)
        switch event.type {
        case "resync": galleryRevision += 1; datasetRevision += 1
        case "changed":
            if event.topics?.contains("gallery") == true { galleryRevision += 1 }
            if event.topics?.contains("datasets") == true { datasetRevision += 1 }
        default: throw URLError(.cannotParseResponse)
        }
    }
}

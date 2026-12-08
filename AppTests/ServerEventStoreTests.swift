import XCTest
import Foundation
@testable import MakeLORA

@MainActor private final class EventSocketStub: ServerEventSocket {
    private var waiting: CheckedContinuation<Data, Error>?
    private var queued: [Data] = []
    private(set) var closed = false
    func receive() async throws -> Data {
        if closed { throw CancellationError() }
        if !queued.isEmpty { return queued.removeFirst() }
        return try await withCheckedThrowingContinuation { waiting = $0 }
    }
    func send(_ value: String) {
        let data = Data(value.utf8)
        if let waiting { self.waiting = nil; waiting.resume(returning: data) }
        else { queued.append(data) }
    }
    func close() { closed = true; waiting?.resume(throwing: CancellationError()); waiting = nil }
}

@MainActor final class ServerEventStoreTests: XCTestCase {
    private let credential = DeviceCredential(server: URL(string: "https://fixture.invalid/MakeLORA")!, deviceID: "device", token: "fixture-token")
    private func settle() async { for _ in 0..<20 { await Task.yield() } }

    func testInitialSnapshotAndTargetedChangesShareOneConnection() async throws {
        let socket = EventSocketStub()
        var requests: [URLRequest] = []
        let store = ServerEventStore { requests.append($0); return socket }
        let watch = Task { await store.watch(credential) }
        await settle()
        socket.send(#"{"type":"resync"}"#)
        await settle()
        XCTAssertEqual(store.galleryRevision, 1)
        XCTAssertEqual(store.datasetRevision, 1)
        socket.send(#"{"type":"changed","topics":["gallery"]}"#)
        await settle()
        XCTAssertEqual(store.galleryRevision, 2)
        XCTAssertEqual(store.datasetRevision, 1)
        XCTAssertEqual(requests.count, 1)
        XCTAssertEqual(requests.first?.url?.absoluteString, "wss://fixture.invalid/MakeLORA/events")
        XCTAssertEqual(requests.first?.value(forHTTPHeaderField: "Authorization"), "Bearer fixture-token")
        store.stop(); watch.cancel(); await watch.value
        XCTAssertTrue(socket.closed)
    }

    func testStoppingAndChangingCredentialsRejectsOldEvents() async {
        let old = EventSocketStub(), replacement = EventSocketStub()
        var count = 0
        let store = ServerEventStore { _ in count += 1; return count == 1 ? old : replacement }
        let first = Task { await store.watch(credential) }
        await settle()
        store.stop(); first.cancel(); await first.value
        old.send(#"{"type":"resync"}"#)
        let changed = DeviceCredential(server: credential.server, deviceID: "other", token: "other-token")
        let second = Task { await store.watch(changed) }
        await settle()
        replacement.send(#"{"type":"resync"}"#)
        await settle()
        XCTAssertEqual(store.galleryRevision, 1)
        XCTAssertEqual(store.datasetRevision, 1)
        XCTAssertTrue(old.closed)
        store.stop(); second.cancel(); await second.value
    }

    func testInsecureServerIsRejected() {
        XCTAssertThrowsError(try ServerEventStore.request(DeviceCredential(server: URL(string: "http://fixture.invalid/MakeLORA")!, deviceID: "device", token: "token")))
    }
}

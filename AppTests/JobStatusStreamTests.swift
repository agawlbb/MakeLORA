import XCTest
import Foundation
@testable import MakeLORA

@MainActor final class JobStatusStreamTests: XCTestCase {
    private let credential = DeviceCredential(server: URL(string: "https://fixture.invalid/MakeLORA")!, deviceID: "device", token: "fixture-token")
    func testRequestUsesExistingPHPAPIAndBearerHeader() throws {
        let request = try JobStatusStream.request(credential, action: "generation_watch", ids: ["b", "a"])
        let parts = try XCTUnwrap(URLComponents(url: request.url!, resolvingAgainstBaseURL: false))
        XCTAssertEqual(parts.path, "/MakeLORA/api.php")
        XCTAssertEqual(parts.queryItems?.first { $0.name == "ids" }?.value, "a,b")
        XCTAssertEqual(request.value(forHTTPHeaderField: "Authorization"), "Bearer fixture-token")
        XCTAssertEqual(request.value(forHTTPHeaderField: "Accept"), "text/event-stream")
    }
    func testHeartbeatsDoNotCauseStatusRefreshes() throws {
        XCTAssertNil(try JobStatusEvent.decode(": keepalive"))
        XCTAssertNil(try JobStatusEvent.decode(""))
        XCTAssertEqual(try JobStatusEvent.decode(#"data: {"type":"changed","pending":false}"#)?.pending, false)
        XCTAssertThrowsError(try JobStatusEvent.decode("data: " + String(repeating: "x", count: 65_537)))
    }
    func testInsecureServerIsRejected() {
        XCTAssertThrowsError(try JobStatusStream.request(DeviceCredential(server: URL(string: "http://fixture.invalid")!, deviceID: "device", token: "token"), action: "generation_watch", ids: ["id"]))
    }
}

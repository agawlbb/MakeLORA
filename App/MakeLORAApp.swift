import SwiftUI

@main struct MakeLORAApp: App {
    @StateObject private var store = ProjectStore()
    @StateObject private var generation = GenerationStore()
    @StateObject private var pairing = PairingStore()
    @StateObject private var events = ServerEventStore()
    @Environment(\.scenePhase) private var phase
    var body: some Scene {
        WindowGroup {
            RootView().environmentObject(store).environmentObject(pairing).environmentObject(generation).environmentObject(events).preferredColorScheme(.dark)
                .task(id: "\(pairing.credential?.server.absoluteString ?? "")-\(pairing.credential?.token ?? "")-\(phase)") {
                    guard phase == .active else { events.stop(); return }
                    await events.watch(pairing.credential)
                }
        }
    }
}

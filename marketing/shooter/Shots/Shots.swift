import XCTest

/// Launches the installed Watercolourlove app once per screen and writes a PNG of each.
/// Environment (passed as TEST_RUNNER_<name> to xcodebuild): SHOTS_OUT = folder, SHOTS_LANDSCAPE = 1,
/// SHOTS_LIST = "name=arg arg|name=arg ...", SHOTS_WAIT = seconds.
final class Shots: XCTestCase {
    func testShoot() throws {
        let env = ProcessInfo.processInfo.environment
        let out = URL(fileURLWithPath: try XCTUnwrap(env["SHOTS_OUT"]))
        let wait = Double(env["SHOTS_WAIT"] ?? "") ?? 7
        try FileManager.default.createDirectory(at: out, withIntermediateDirectories: true)
        XCUIDevice.shared.orientation = env["SHOTS_LANDSCAPE"] == "1" ? .landscapeLeft : .portrait
        let app = XCUIApplication(bundleIdentifier: "de.markusfreise.watercolourlove")
        for item in try XCTUnwrap(env["SHOTS_LIST"]).split(separator: "|") {
            let parts = item.split(separator: "=", maxSplits: 1).map(String.init)
            app.terminate()
            app.launchArguments = parts.count > 1 ? parts[1].split(separator: " ").map(String.init) : []
            app.launch()
            Thread.sleep(forTimeInterval: wait)
            try XCUIScreen.main.screenshot().pngRepresentation.write(to: out.appendingPathComponent("\(parts[0]).png"))
        }
        app.terminate()
        XCUIDevice.shared.orientation = .portrait
    }
}

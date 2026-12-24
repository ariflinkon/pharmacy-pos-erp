import Capacitor
import UIKit
import WebKit

/// Printing and opening files, which a page inside an app cannot do by itself.
@objc(PhonePlugin)
public class PhonePlugin: CAPPlugin, CAPBridgedPlugin, WKNavigationDelegate {
    public let identifier = "PhonePlugin"
    public let jsName = "Phone"
    public let pluginMethods: [CAPPluginMethod] = [
        CAPPluginMethod(name: "print", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "open", returnType: CAPPluginReturnPromise)
    ]

    /// Kept until the print dialogue has taken the page over.
    private var paper: WKWebView?
    private var waiting: CAPPluginCall?

    private var folder: URL { FileManager.default.temporaryDirectory.appendingPathComponent("opened", isDirectory: true) }

    override public func load() {
        try? FileManager.default.removeItem(at: folder)
    }

    @objc func print(_ call: CAPPluginCall) {
        guard let html = call.getString("html") else { return call.reject("NO_PAGE") }
        DispatchQueue.main.async {
            let home = Bundle.main.bundleURL.appendingPathComponent("public", isDirectory: true)
            let page = home.deletingLastPathComponent()
            let view = WKWebView(frame: CGRect(x: 0, y: 0, width: 595, height: 842))
            view.navigationDelegate = self
            self.paper = view
            self.waiting = call
            // A page from a string may not read files beside it, so the fonts are written into it.
            view.loadHTMLString(Self.withFonts(html, from: home), baseURL: page)
        }
    }

    private static func withFonts(_ html: String, from home: URL) -> String {
        var out = html
        let files = (try? FileManager.default.contentsOfDirectory(at: home.appendingPathComponent("fonts"), includingPropertiesForKeys: nil)) ?? []
        for file in files where file.pathExtension == "woff2" {
            guard out.contains("./fonts/" + file.lastPathComponent), let data = try? Data(contentsOf: file) else { continue }
            out = out.replacingOccurrences(of: "./fonts/" + file.lastPathComponent, with: "data:font/woff2;base64," + data.base64EncodedString())
        }
        return out
    }

    public func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        guard let call = waiting else { return }
        waiting = nil
        let printer = UIPrintInteractionController.shared
        let info = UIPrintInfo.printInfo()
        info.jobName = call.getString("name") ?? "memo"
        info.outputType = .grayscale
        printer.printInfo = info
        printer.printFormatter = webView.viewPrintFormatter()
        printer.present(animated: true) { [weak self] _, _, _ in
            self?.paper = nil
            call.resolve()
        }
    }

    @objc func open(_ call: CAPPluginCall) {
        guard let text = call.getString("data"), let data = Data(base64Encoded: text) else { return call.reject("NO_FILE") }
        let name = URL(fileURLWithPath: call.getString("name") ?? "file").lastPathComponent
        let file = folder.appendingPathComponent(name)
        do {
            try? FileManager.default.removeItem(at: folder)
            try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
            try data.write(to: file, options: .completeFileProtection)
        } catch {
            return call.reject("NOT_KEPT")
        }
        DispatchQueue.main.async {
            let sheet = UIActivityViewController(activityItems: [file], applicationActivities: nil)
            sheet.popoverPresentationController?.sourceView = self.bridge?.viewController?.view
            self.bridge?.viewController?.present(sheet, animated: true)
            call.resolve()
        }
    }
}

import AppKit
import ApplicationServices
import ImageIO
import OSLog
import UniformTypeIdentifiers

private struct DispatchBundle: Decodable {
    struct Attachment: Decodable {
        let name: String
        let content_base64: Data
    }

    let order_id: Int
    let username: String
    let caption: String
    let files: [Attachment]
}

private struct DispatchError: LocalizedError {
    let message: String
    init(_ message: String) { self.message = message }
    var errorDescription: String? { message }
}

private final class HandoffRequestDelegate: NSObject, URLSessionTaskDelegate {
    func urlSession(_ session: URLSession, task: URLSessionTask,
                    willPerformHTTPRedirection response: HTTPURLResponse, newRequest request: URLRequest,
                    completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}

private enum Handoff {
    static func redeem(_ request: URLRequest) async throws -> DispatchBundle {
        let config = URLSessionConfiguration.ephemeral
        config.urlCache = nil
        config.httpShouldSetCookies = false
        if request.url?.host == "127.0.0.1" { config.connectionProxyDictionary = [:] }
        config.timeoutIntervalForRequest = 25
        let session = URLSession(configuration: config, delegate: HandoffRequestDelegate(), delegateQueue: nil)
        defer { session.finishTasksAndInvalidate() }
        let (data, response) = try await session.data(for: request)
        guard let http = response as? HTTPURLResponse, http.statusCode == 200 else {
            if let http = response as? HTTPURLResponse, (400..<500).contains(http.statusCode),
               data.count < 4096, let payload = try? JSONSerialization.jsonObject(with: data) as? [String: Any],
               let reason = payload["message"] as? String, !reason.isEmpty, reason.count < 220 {
                throw DispatchError(reason)
            }
            throw DispatchError("CRM не підготувала вкладення або термін дії запиту минув. Відкрийте замовлення й повторіть спробу.")
        }
        guard data.count <= 24 * 1024 * 1024, http.mimeType == "application/json" else {
            throw DispatchError("CRM повернула завеликий або неочікуваний пакет вкладень.")
        }
        let bundle = try JSONDecoder().decode(DispatchBundle.self, from: data)
        guard bundle.order_id > 0, bundle.username.range(of: "^[A-Za-z][A-Za-z0-9_]{3,31}$", options: .regularExpression) != nil,
              !bundle.caption.isEmpty, bundle.files.count >= 2 else {
            throw DispatchError("У замовленні бракує контакту, фото або ТТН.")
        }
        return bundle
    }

    static func writeFiles(_ bundle: DispatchBundle, in directory: URL) throws -> [URL] {
        var urls: [URL] = []
        var hasWaybill = false
        for (index, file) in bundle.files.enumerated() {
            let bytes = file.content_base64
            let isPDF = (file.name as NSString).pathExtension.lowercased() == "pdf"
            let url: URL
            if isPDF {
                guard !hasWaybill, bytes.starts(with: Data("%PDF-".utf8)) else {
                    throw DispatchError("Файл ТТН пошкоджений.")
                }
                hasWaybill = true
                let filename = (file.name as NSString).lastPathComponent
                url = directory.appendingPathComponent(filename)
                try bytes.write(to: url, options: .atomic)
            } else {
                // JPEG відображається як фото й для товарів, які CRM зберігає у WebP.
                url = directory.appendingPathComponent("Фото-\(bundle.order_id)-\(index + 1).jpg")
                let options: [CFString: Any] = [kCGImageSourceCreateThumbnailFromImageAlways: true,
                    kCGImageSourceCreateThumbnailWithTransform: true, kCGImageSourceThumbnailMaxPixelSize: 4096]
                guard let source = CGImageSourceCreateWithData(bytes as CFData, nil),
                      let image = CGImageSourceCreateThumbnailAtIndex(source, 0, options as CFDictionary),
                      let destination = CGImageDestinationCreateWithURL(url as CFURL, UTType.jpeg.identifier as CFString, 1, nil) else {
                    throw DispatchError("Не вдалося підготувати фото товару.")
                }
                CGImageDestinationAddImage(destination, image, [kCGImageDestinationLossyCompressionQuality: 0.94] as CFDictionary)
                guard CGImageDestinationFinalize(destination) else { throw DispatchError("Не вдалося записати фото товару.") }
            }
            urls.append(url)
        }
        guard hasWaybill else { throw DispatchError("У замовленні бракує ТТН у PDF.") }
        return urls
    }
}

// Перед запитом системного дозволу зберігаємо тільки чернетку з уже отриманими файлами.
// Одноразовий ключ CRM сюди не записується.
private struct PendingDraft: Codable {
    let created: Date
    let folder: UUID
    let username: String
    let caption: String
    let filenames: [String]
}

@MainActor
private final class AppDelegate: NSObject, NSApplicationDelegate {
    private let fm = FileManager.default
    private let log = Logger(subsystem: "ua.domcrm.DropDispatch", category: "draft")
    private let staging = FileManager.default.temporaryDirectory.appendingPathComponent("ua.domcrm.DropDispatch", isDirectory: true)
    private var manifest: URL { staging.appendingPathComponent("pending.json") }
    private var preparing = false
    private var waitingForAccess: NSAlert?
    private var replacement: URLRequest?
    private var activeRequest: URLRequest?

    func applicationDidFinishLaunching(_ notification: Notification) {
        try? fm.createDirectory(at: staging, withIntermediateDirectories: true, attributes: [.posixPermissions: 0o700])
        let paths = (try? fm.contentsOfDirectory(at: staging, includingPropertiesForKeys: [.creationDateKey])) ?? []
        for path in paths {
            if let date = try? path.resourceValues(forKeys: [.creationDateKey]).creationDate, date < Date().addingTimeInterval(-86400) {
                try? fm.removeItem(at: path)
            }
        }
        // Після «Завершити й відкрити знову» попередня дія користувача ще чинна.
        if !preparing, pendingDraft() != nil { begin(nil) }
    }

    private func pendingDraft() -> PendingDraft? {
        guard let data = try? Data(contentsOf: manifest),
              let draft = try? JSONDecoder().decode(PendingDraft.self, from: data),
              (0...600).contains(Date().timeIntervalSince(draft.created)),
              draft.filenames.count > 1, draft.filenames.allSatisfy({ !$0.isEmpty && $0 == ($0 as NSString).lastPathComponent }) else {
            return nil
        }
        return draft
    }

    private func persist(_ bundle: DispatchBundle) throws -> PendingDraft {
        let id = UUID()
        let folder = staging.appendingPathComponent(id.uuidString, isDirectory: true)
        try fm.createDirectory(at: folder, withIntermediateDirectories: true, attributes: [.posixPermissions: 0o700])
        do {
            let urls = try Handoff.writeFiles(bundle, in: folder)
            let draft = PendingDraft(created: Date(), folder: id, username: bundle.username, caption: bundle.caption,
                                     filenames: urls.map { $0.lastPathComponent })
            try JSONEncoder().encode(draft).write(to: manifest, options: .atomic)
            return draft
        } catch {
            try? fm.removeItem(at: folder)
            throw error
        }
    }

    func application(_ application: NSApplication, open urls: [URL]) {
        guard urls.count == 1, let url = urls.first,
              let request = HandoffRequest.make(from: url) else { return }
        if let waiting = waitingForAccess {
            // Нове замовлення, зокрема з іншого сервера, не має продовжувати попередню чернетку.
            if request.url != activeRequest?.url ||
                request.value(forHTTPHeaderField: "Authorization") != activeRequest?.value(forHTTPHeaderField: "Authorization") {
                replacement = request
                NSApp.stopModal(withCode: .abort)
            } else if AXIsProcessTrusted() { NSApp.stopModal(withCode: .alertFirstButtonReturn) }
            else { waiting.window.makeKeyAndOrderFront(nil) }
            return
        }
        begin(request)
    }

    private func begin(_ request: URLRequest?) {
        guard !preparing else { return }
        preparing = true
        activeRequest = request
        Task {
            defer {
                preparing = false
                activeRequest = nil
                if let next = replacement {
                    replacement = nil
                    begin(next)
                }
            }
            do {
                let draft: PendingDraft
                if let request {
                    let bundle = try await Handoff.redeem(request)
                    draft = try persist(bundle)
                    log.notice("Order attachments staged")
                } else if let saved = pendingDraft() {
                    draft = saved
                    log.notice("Resuming pending order")
                } else { return }
                if !AXIsProcessTrusted() {
                    do { try TelegramComposer.preflight() }
                    catch where !AXIsProcessTrusted() {
                        log.notice("Waiting for Accessibility permission")
                        guard await requestAccess() else { return }
                    }
                }
                try TelegramComposer.preflight()
                guard pendingDraft()?.folder == draft.folder else {
                    throw DispatchError("Час підготовки минув. Відкрийте замовлення в CRM і натисніть кнопку ще раз.")
                }
                let folder = staging.appendingPathComponent(draft.folder.uuidString, isDirectory: true)
                let files = draft.filenames.map { folder.appendingPathComponent($0) }
                // Після передачі Telegram міг прийняти файли навіть при перериванні процесу.
                // Забираємо позначку до відкриття чату, щоб перезапуск не дублював вкладення.
                try fm.removeItem(at: manifest)
                log.notice("Accessibility ready; preparing Telegram preview")
                try await TelegramComposer.prepare(username: draft.username, caption: draft.caption, files: files)
                log.notice("Telegram attachment preview verified")
            } catch {
                log.error("Order handoff did not complete")
                let alert = NSAlert()
                alert.messageText = "Підготовка вкладень у Telegram"
                alert.informativeText = error.localizedDescription
                alert.addButton(withTitle: "Зрозуміло")
                NSApp.activate(ignoringOtherApps: true)
                alert.runModal()
            }
        }
    }

    private func requestAccess() async -> Bool {
        let alert = NSAlert()
        alert.messageText = "Фото й ТТН готові. Потрібен дозвіл macOS"
        alert.informativeText = "Відкрийте «Системні параметри» → «Приватність і безпека» → «Доступність». Увімкніть DOM CRM Dispatch. Якщо macOS запропонує перезапустити застосунок, погодьтеся — замовлення збережено на 10 хвилин."
        alert.addButton(withTitle: "Дозвіл надано — продовжити")
        let settings = alert.addButton(withTitle: "Системні параметри")
        settings.target = self
        settings.action = #selector(showSettings)
        alert.addButton(withTitle: "Скасувати")
        waitingForAccess = alert
        defer { waitingForAccess = nil }
        // Окремий таймер працює також у модальному циклі AppKit.
        let timer = Timer(timeInterval: 0.6, repeats: true) { _ in
            if AXIsProcessTrusted() { NSApp.stopModal(withCode: .alertFirstButtonReturn) }
        }
        RunLoop.main.add(timer, forMode: .common)
        defer { timer.invalidate() }
        let choice = alert.runModal()
        guard choice == .alertFirstButtonReturn else {
            try? fm.removeItem(at: manifest)
            return false
        }
        if AXIsProcessTrusted() { return true }
        // macOS іноді застосовує зміну дозволу тільки до нового процесу.
        // Перезапуск відбувається лише після явного натискання кнопки користувачем.
        let configuration = NSWorkspace.OpenConfiguration()
        configuration.createsNewApplicationInstance = true
        do {
            _ = try await NSWorkspace.shared.openApplication(at: Bundle.main.bundleURL, configuration: configuration)
            NSApp.terminate(nil)
        } catch {
            let failure = NSAlert()
            failure.messageText = "Перезапустіть DOM CRM Dispatch"
            failure.informativeText = "Чернетку збережено. Відкрийте застосунок з папки «Програми», щоб продовжити."
            failure.runModal()
        }
        return false
    }

    @objc private func showSettings() {
        if let url = URL(string: "x-apple.systempreferences:com.apple.preference.security?Privacy_Accessibility") {
            NSWorkspace.shared.open(url)
        }
    }
}

@main
private enum DropDispatchApp {
    @MainActor static func main() {
        let app = NSApplication.shared
        let delegate = AppDelegate()
        app.setActivationPolicy(.accessory)
        app.delegate = delegate
        withExtendedLifetime(delegate) { app.run() }
    }
}

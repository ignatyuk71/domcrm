import AppKit
import ApplicationServices

@MainActor
enum TelegramComposer {
    private static let bundleID = "ru.keepcoder.Telegram"

    private struct Failure: LocalizedError {
        let errorDescription: String?
        init(_ text: String) { errorDescription = text }
    }

    static func preflight() throws {
        guard NSWorkspace.shared.urlForApplication(withBundleIdentifier: bundleID) != nil else {
            throw Failure("Установіть Telegram для macOS, щоб відкрити чат із вкладеннями.")
        }
        let prompt = kAXTrustedCheckOptionPrompt.takeUnretainedValue() as String
        guard AXIsProcessTrustedWithOptions([prompt: true] as CFDictionary) else {
            throw Failure("У Системних параметрах відкрийте «Приватність і безпека» → «Доступність» і дозвольте цьому застосунку керувати Telegram. Потім повторіть дію в CRM.")
        }
    }

    static func prepare(username: String, caption: String, files: [URL]) async throws {
        try preflight()
        let handle = username.hasPrefix("@") ? String(username.dropFirst()) : username
        guard handle.range(of: #"^[a-zA-Z][a-zA-Z0-9_]{3,31}$"#, options: .regularExpression) != nil,
              !caption.isEmpty, files.count >= 2, files.allSatisfy({ $0.isFileURL && FileManager.default.isReadableFile(atPath: $0.path) }),
              let appURL = NSWorkspace.shared.urlForApplication(withBundleIdentifier: bundleID) else {
            throw Failure("Перевірте ім’я дропера, текст і файли замовлення в CRM.")
        }

        // Новий маркер пов’язує саме цей запит до @username з конкретним полем відкритого чату.
        let marker = "DOM-CRM · " + UUID().uuidString
        var link = URLComponents()
        link.scheme = "tg"
        link.host = "resolve"
        link.queryItems = [URLQueryItem(name: "domain", value: handle), URLQueryItem(name: "text", value: marker)]
        guard let target = link.url else { throw Failure("Перевірте контакт дропера в CRM.") }
        let configuration = NSWorkspace.OpenConfiguration()
        configuration.activates = true
        let telegram = try await NSWorkspace.shared.open([target], withApplicationAt: appURL, configuration: configuration)
        guard telegram.bundleIdentifier == bundleID else { throw Failure("Не вдалося відкрити Telegram для macOS.") }
        let application = AXUIElementCreateApplication(telegram.processIdentifier)
        AXUIElementSetMessagingTimeout(application, 0.3)

        guard let composer: AXUIElement = await wait(seconds: 9, for: {
            guard telegram.isActive, let window = child(application, kAXFocusedWindowAttribute) else { return nil }
            if let focused = child(application, kAXFocusedUIElementAttribute), isEditor(focused), content(focused) == marker { return focused }
            return search(in: window) { isEditor($0) && content($0) == marker }
        }) else {
            throw Failure("Telegram не підтвердив відкриття чату @\(handle). Вкладення не вставлено. Перевірте, що ви увійшли в Telegram і бачите цей чат.")
        }
        guard telegram.isActive, content(composer) == marker else {
            throw Failure("Змінилося активне поле Telegram. Відкрийте замовлення ще раз.")
        }
        if child(application, kAXFocusedUIElementAttribute).map({ CFEqual($0, composer) }) != true {
            _ = setAttribute(composer, kAXFocusedAttribute, kCFBooleanTrue)
        }
        guard let focused = child(application, kAXFocusedUIElementAttribute), CFEqual(focused, composer) else {
            throw Failure("Змінилося активне поле Telegram. Відкрийте замовлення ще раз.")
        }

        // Заміна через виділений текст повідомляє редактору про зміну, як при звичайному введенні.
        guard replaceText(in: composer, with: caption) else {
            if content(composer) == marker { _ = replaceText(in: composer, with: "") }
            throw Failure("Не вдалося заповнити чернетку в Telegram. Вкладення не вставлено.")
        }
        guard telegram.isActive, let current = child(application, kAXFocusedUIElementAttribute), CFEqual(current, composer), content(composer) == caption else {
            throw Failure("Відкритий чат змінився. Вкладення не вставлено.")
        }

        let pasteboard = NSPasteboard.general
        let previous: [NSPasteboardWriting] = (pasteboard.pasteboardItems ?? []).map { item -> NSPasteboardItem in
            let copy = NSPasteboardItem()
            for type in item.types {
                if let data = item.data(forType: type) { copy.setData(data, forType: type) }
            }
            return copy
        }
        pasteboard.clearContents()
        let wroteFiles = pasteboard.writeObjects(files.map { $0 as NSURL })
        let change = pasteboard.changeCount
        defer {
            // Якщо користувач уже щось скопіював, його новий вміст має пріоритет.
            if pasteboard.changeCount == change {
                pasteboard.clearContents()
                if !previous.isEmpty { _ = pasteboard.writeObjects(previous) }
            }
        }
        guard wroteFiles, telegram.isActive, let editor = child(application, kAXFocusedUIElementAttribute), CFEqual(editor, composer), content(composer) == caption else {
            throw Failure("Не вдалося підготувати вставлення файлів у потрібний чат.")
        }
        try pasteFiles(to: telegram.processIdentifier)

        let names = Set(files.map { $0.lastPathComponent.lowercased() })
        let preview: AXUIElement? = await wait(seconds: 7, for: {
            guard telegram.isActive, let window = child(application, kAXFocusedWindowAttribute) else { return nil }
            var displayedNames = Set<String>()
            var hasCount = false
            var hasCaption = false
            // Звіряємо весь список або кількість у заголовку попереднього перегляду.
            return search(in: window) { element in
                for label in descriptions(element) where !label.isEmpty {
                    let text = label.lowercased()
                    if names.contains(text) { displayedNames.insert(text) }
                    hasCaption = hasCaption || captionPlaceholder(text)
                    if !hasCount {
                        let count = files.count
                        let pattern = "^(?:send|надіслати|відправити|отправить)\\s+\(count)\\s+(?:files?|media|файл[а-яії]*|медіа|медиа)[.!…]?$"
                        hasCount = text.range(of: pattern, options: .regularExpression) != nil
                    }
                }
                return displayedNames == names || (hasCount && (hasCaption || !displayedNames.isEmpty))
            }
        })
        guard preview != nil, let window = child(application, kAXFocusedWindowAttribute) else {
            throw Failure("Перевірте вікно Telegram: застосунок не зміг підтвердити появу попереднього перегляду вкладень. Повторно файли не вставлялися.")
        }
        // Клієнт може сам перенести чернетку в підпис. Інакше заповнюємо поле підпису.
        let previewEditor = search(in: window) { element in
            guard isEditor(element), !CFEqual(element, composer) else { return false }
            return descriptions(element).contains(where: captionPlaceholder) || content(element) == caption
        } ?? child(application, kAXFocusedUIElementAttribute).flatMap { element -> AXUIElement? in
            isEditor(element) && !CFEqual(element, composer) ? element : nil
        }
        guard let field = previewEditor else {
            throw Failure("Вкладення підготовлено. Telegram не відкрив для перевірки поле підпису. Перегляньте текст перед надсиланням.")
        }
        if content(field) != caption {
            guard telegram.isActive, content(field).isEmpty, replaceText(in: field, with: caption) else {
                throw Failure("Файли підготовлено. Перевірте підпис до вкладень у Telegram перед надсиланням.")
            }
        }
        // Перед користувачем залишається вікно підтвердження Telegram.
    }

    private static func pasteFiles(to pid: pid_t) throws {
        let source = CGEventSource(stateID: .combinedSessionState)
        guard let down = CGEvent(keyboardEventSource: source, virtualKey: 9, keyDown: true),
              let up = CGEvent(keyboardEventSource: source, virtualKey: 9, keyDown: false) else {
            throw Failure("macOS не змогла передати вкладення в Telegram.")
        }
        down.flags = .maskCommand
        up.flags = .maskCommand
        down.postToPid(pid)
        up.postToPid(pid)
    }

    private static func replaceText(in element: AXUIElement, with value: String) -> Bool {
        var range = CFRange(location: 0, length: (content(element) as NSString).length)
        if let selected = AXValueCreate(.cfRange, &range), setAttribute(element, kAXSelectedTextRangeAttribute, selected),
           setAttribute(element, kAXSelectedTextAttribute, value as CFString), content(element) == value { return true }
        return setAttribute(element, kAXValueAttribute, value as CFString) && content(element) == value
    }

    private static func captionPlaceholder(_ value: String) -> Bool {
        let text = value.lowercased().trimmingCharacters(in: CharacterSet.whitespacesAndNewlines.union(.punctuationCharacters))
        return ["add a caption", "add caption", "додати підпис", "додайте підпис", "добавить подпись", "добавьте подпись"].contains(text)
    }

    private static func isEditor(_ element: AXUIElement) -> Bool {
        [kAXTextAreaRole, kAXTextFieldRole].contains(string(element, kAXRoleAttribute))
    }

    private static func content(_ element: AXUIElement) -> String { string(element, kAXValueAttribute) }

    private static func descriptions(_ element: AXUIElement) -> [String] {
        [kAXTitleAttribute, kAXDescriptionAttribute, kAXPlaceholderValueAttribute, kAXValueAttribute].map { string(element, $0) }
    }

    private static func setAttribute(_ element: AXUIElement, _ key: String, _ value: CFTypeRef) -> Bool {
        AXUIElementSetAttributeValue(element, key as CFString, value) == .success
    }

    private static func attribute(_ element: AXUIElement, _ key: String) -> CFTypeRef? {
        var value: CFTypeRef?
        guard AXUIElementCopyAttributeValue(element, key as CFString, &value) == .success else { return nil }
        return value
    }

    private static func child(_ element: AXUIElement, _ key: String) -> AXUIElement? {
        guard let value = attribute(element, key), CFGetTypeID(value) == AXUIElementGetTypeID() else { return nil }
        return (value as! AXUIElement)
    }

    private static func string(_ element: AXUIElement, _ key: String) -> String {
        let value = attribute(element, key)
        return (value as? String) ?? (value as? NSAttributedString)?.string ?? ""
    }

    private static func search(in root: AXUIElement, where matches: (AXUIElement) -> Bool) -> AXUIElement? {
        var nodes = [root]
        var index = 0
        while index < nodes.count && index < 600 {
            let element = nodes[index]
            index += 1
            if matches(element) { return element }
            let children = attribute(element, kAXChildrenAttribute) as? [AXUIElement] ?? []
            nodes.append(contentsOf: children.prefix(max(0, 600 - nodes.count)))
        }
        return nil
    }

    private static func wait<T>(seconds: TimeInterval, for find: () -> T?) async -> T? {
        let deadline = Date().addingTimeInterval(seconds)
        repeat {
            if let value = find() { return value }
            try? await Task.sleep(nanoseconds: 160_000_000)
        } while !Task.isCancelled && Date() < deadline
        return nil
    }
}

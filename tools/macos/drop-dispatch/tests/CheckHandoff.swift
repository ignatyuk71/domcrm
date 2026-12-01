import Foundation

// Офлайн-тест: перевіряє сам HTTP-запит, не запускаючи Telegram або мережу.
@main
enum CheckHandoff {
    static func main() {
        let token = String(repeating: "a1", count: 32)
        let prefix = "domcrm-drop://prepare?"
        let local = "http://127.0.0.1:8786/local/dropshipping/mac-handoff/redeem"
        let production = "https://domcrm.com.ua/dropshipping/mac-handoff/redeem"
        let supported = [
            ("token=" + token, local),
            ("token=" + token + "&source=local", local),
            ("token=" + token + "&source=production", production),
            ("source=production&token=" + token, production),
        ]
        for (query, expected) in supported {
            let request = HandoffRequest.make(from: URL(string: prefix + query)!)
            precondition(request?.url?.absoluteString == expected)
            precondition(request?.httpMethod == "POST")
            precondition(request?.value(forHTTPHeaderField: "Authorization") == "Bearer " + token)
            precondition(request?.value(forHTTPHeaderField: "Accept") == "application/json")
        }

        let invalid = [
            "https://prepare?token=" + token,
            "domcrm-drop://prepare.evil.invalid?token=" + token,
            "domcrm-drop://intruder@prepare?token=" + token,
            "domcrm-drop://prepare:443?token=" + token,
            "domcrm-drop://prepare/path?token=" + token,
            prefix + "token=" + token + "#secret",
            prefix + "token=" + token + "&source",
            prefix + "token=" + token + "&source=",
            prefix + "token=" + token + "&source=https://example.invalid",
            prefix + "token=" + token + "&source=Production",
            prefix + "token=" + token + "&source=local&source=production",
            prefix + "token=" + token + "&token=" + token,
            prefix + "token=" + token + "&url=https://example.invalid",
            prefix + "source=production",
            prefix + "source=production&token=" + token.uppercased(),
            prefix + "source=production&token=" + String(token.dropLast()),
        ]
        for link in invalid {
            precondition(HandoffRequest.make(from: URL(string: link)!) == nil)
        }
        print("Перевірено \(supported.count) допустимих та \(invalid.count) недопустимих посилань.")
    }
}

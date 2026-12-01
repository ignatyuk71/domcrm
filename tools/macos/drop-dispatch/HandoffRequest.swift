import Foundation

enum HandoffRequest {
    // У схемі дозволено вибрати лише одне з двох наперед визначених джерел.
    // Довільна адреса з посилання ніколи не отримує одноразовий ключ.
    static func make(from url: URL) -> URLRequest? {
        guard url.absoluteString.hasPrefix("domcrm-drop://prepare?"),
              let parts = URLComponents(url: url, resolvingAgainstBaseURL: false),
              parts.fragment == nil, let items = parts.queryItems else { return nil }
        let tokens = items.filter { $0.name == "token" }
        let sources = items.filter { $0.name == "source" }
        guard tokens.count == 1, sources.count <= 1, items.count == tokens.count + sources.count,
              let token = tokens[0].value, token.utf8.count == 64,
              token.utf8.allSatisfy({ (48...57).contains($0) || (97...102).contains($0) }) else { return nil }

        let endpoint: URL
        if sources.isEmpty || sources[0].value == "local" {
            endpoint = URL(string: "http://127.0.0.1:8786/local/dropshipping/mac-handoff/redeem")!
        } else if sources[0].value == "production" {
            endpoint = URL(string: "https://domcrm.com.ua/dropshipping/mac-handoff/redeem")!
        } else {
            return nil
        }
        var request = URLRequest(url: endpoint)
        request.httpMethod = "POST"
        request.setValue("Bearer " + token, forHTTPHeaderField: "Authorization")
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        return request
    }
}

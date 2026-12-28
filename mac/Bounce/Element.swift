import ApplicationServices

/// Ein Bedienelement von Logic, gelesen über die Bedienungshilfen.
struct Element {
    let raw: AXUIElement

    func value(_ attribute: String) -> CFTypeRef? {
        var result: CFTypeRef?

        return AXUIElementCopyAttributeValue(raw, attribute as CFString, &result) == .success ? result : nil
    }

    func text(_ attribute: String) -> String {
        value(attribute) as? String ?? ""
    }

    func element(_ attribute: String) -> Element? {
        guard let found = value(attribute), CFGetTypeID(found) == AXUIElementGetTypeID() else { return nil }

        return Element(raw: found as! AXUIElement)
    }

    func elements(_ attribute: String) -> [Element] {
        (value(attribute) as? [AXUIElement] ?? []).map(Element.init)
    }

    var role: String { text(kAXRoleAttribute) }
    var title: String { text(kAXTitleAttribute).plain }
    var children: [Element] { elements(kAXChildrenAttribute) }
    var isEnabled: Bool { value(kAXEnabledAttribute) as? Bool ?? false }

    /// Öffnet der Klick einen Dialog, kommt die Antwort erst nach dessen Ende
    /// und gilt als Fehler. Ob er gewirkt hat, zeigt deshalb nur das Ergebnis.
    func press() {
        AXUIElementPerformAction(raw, kAXPressAction as CFString)
    }

    /// Alle Elemente darunter, begrenzt, damit große Fenster nicht aufhalten.
    func descendants(limit: Int = 600, skipping skipped: Set<String> = []) -> [Element] {
        var found: [Element] = []
        var queue = children

        while !queue.isEmpty, found.count < limit {
            let next = queue.removeFirst()
            found.append(next)

            if !skipped.contains(next.role) { queue.append(contentsOf: next.children) }
        }

        return found
    }

    /// Was in einem Dialog zu bedienen ist, ohne den Inhalt von Listen. Im
    /// Sichern-Dialog wären das alle Dateien.
    func controls() -> [Element] {
        descendants(limit: 400, skipping: [kAXBrowserRole, kAXOutlineRole, kAXTableRole, kAXListRole, kAXScrollAreaRole])
    }

    var summary: String {
        "\(role) „\(title)“ \(text(kAXIdentifierAttribute)) = \(text(kAXValueAttribute).prefix(80)) \(isEnabled ? "" : "(aus)")"
    }
}

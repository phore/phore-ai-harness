# CardDAV-Tools

Kontakte gezielt lesen, ohne das Adressbuch vorab in den Agentenkontext
zu laden. Die Anwendung registriert das Toolset und legt den Scope fest.

[Beispiel mit CardDAV-Client](../../../examples/19-carddav-tools.php)

## Registrierung

Die Anwendung stellt zwei exakte Reader bereit. Jeder Reader liefert
einen Kontakt als Array oder `null`; mehrere Treffer sind ein Fehler.
`uid` und `emailAddresses` sind für die Prüfung erforderlich.

```php
// $findByEmail und $findById sind die Reader des konfigurierten Adressbuchs.
// Rückgabe: ['uid' => 'contact-1', 'name' => 'Anna',
//            'emailAddresses' => ['anna@example.org'], 'status' => 'new'].
$contacts = new CardDavToolSet(
    findByEmail: $findByEmail,
    findById: $findById,
    policy: new CardDavPolicy(
        allowedUids: ['contact-1'],
        allowedEmails: ['anna@example.org'],
        fields: ['name', 'emailAddresses', 'status'],
    ),
);
$context->addToolSet($contacts);
```

Reader werden erst bei einem Tool-Aufruf verwendet. Sie dürfen aktuelle
DTOs einschließlich noch nicht gespeicherter Änderungen zurückgeben.
Das Toolset hält keine zweite Kontaktkopie und schreibt nichts.

## Tools

| Tool | Parameter | Ergebnis |
|---|---|---|
| `carddav_search` | `email`, optional `fields` | `contacts`: leere Liste oder genau ein Kontakt |
| `carddav_read` | `uid`, optional `fields` | `contact`: Kontakt oder `null` |

Die Suche akzeptiert ausschließlich eine vollständige E-Mail-Adresse.
Es gibt keine freie Namenssuche, Wildcards oder Adressbuchauflistung.
`fields: []` verwendet die konfigurierten Felder; eine explizite Liste
schränkt sie weiter ein. `uid` wird immer ausgegeben.

## Policy und Budgets

| Einstellung | Default | Wirkung |
|---|---|---|
| `allowedUids` | `null` | Exakte erlaubte Kontakt-UIDs |
| `allowedEmails` | `null` | Erlaubte Suchadressen und mindestens eine passende Kontaktadresse |
| `fields` | UID, Name, E-Mail-Adressen, Organisation | Explizite Feldprojektion |
| `maxOutputBytes` | 8192 | JSON-Bytes je erfolgreicher Antwort |
| `maxCalls` | 32 | Tool-Aufrufe je Instanz, einschließlich abgewiesener Zugriffe |
| `maxTotalOutputBytes` | 65536 | JSON-Bytes aller erfolgreichen Antworten |

Bei beiden Allowlists bedeutet `null` uneingeschränkt und `[]` kein
Zugriff. Sind beide gesetzt, müssen beide passen. E-Mail-Adressen werden
kleingeschrieben; UIDs werden exakt verglichen.

Zugriffe und Felder werden vor dem Reader-Aufruf geprüft, soweit der
Suchschlüssel dies erlaubt. Jeder zurückgegebene Kontakt wird erneut
gegen UID und Adressen geprüft. Ein vorheriger Suchtreffer ersetzt diese
Prüfung nicht. PHOTO und rohe X-Properties werden nicht freigegeben;
ausgewählte eigene DTO-Felder müssen explizit konfiguriert werden.

Zu große Antworten werden mit einem korrigierbaren Tool-Fehler
abgewiesen: weniger Felder anfordern. Es gibt keine stille Kürzung.
Erschöpfte Aufruf-/Gesamtbudgets beenden den Lauf mit einer Exception.
Pro Kontakt-Scope und Agentenlauf eine neue Instanz erstellen;
geklonte Kontexte teilen dieselbe Instanz und deren Budgets.

## Reader und optionale Abhängigkeit

Das Toolset benötigt keine CardDAV-Library. Es verwendet ausschließlich
die injizierten Reader. Das Beispiel bindet
`mstilkerich/carddavclient:^1.6` ein; diese Abhängigkeit installiert die
Anwendung selbst.

Reader müssen exakt auf dem Server suchen, nur benötigte Properties
anfordern und mehrdeutige Treffer ablehnen. Der Beispiel-REPORT fordert
höchstens zwei Kontakte an, um Mehrdeutigkeit zu erkennen. Seine
Ergebnisanzahl ist ein Serverlimit, kein Byte-Limit für die HTTP-Antwort.
Zeit- und Downloadlimits gehören in den verwendeten Transport; die
Tool-Policy begrenzt die Ausgabe an das Modell.

Benutzername und Collection kommen im Beispiel aus der HTTPS-URL,
das Passwort aus einer separat angegebenen Datei. Es wird keine
Verbindung beim Registrieren geöffnet. Zugangsdaten sind ausschließlich
Anwendungskonfiguration und keine Tool-Argumente.

# AI-Kontext, vorbereitete Prompts und gezielte Änderungen

Verwende für normale Aufrufe weiterhin die globalen `phore_ai_*`-Funktionen.
Für zusammenhängende
Arbeitsschritte erhalten sie `options['ai_context']`. Alternativ kannst du
`new AiContext()` erstellen und die entsprechenden Methoden direkt aufrufen.
Beide Wege verwenden dieselben Traits und dieselbe Ausführungslogik.

Die Beispiele setzen `vendor/autoload.php` und konfigurierte Zugangsdaten
voraus. Der Einstieg beginnt bewusst mit den globalen Helpern unter
[`examples/01-basic-functions.php`](../examples/01-basic-functions.php).
[`examples/02-context.php`](../examples/02-context.php) führt danach den
expliziten `AiContext` mit Checkpoint, Rollback und State-Export/Import ein.
Das Task-Beispiel steht unter [`examples/04-task.php`](../examples/04-task.php).

## Mehrstufige Aufträge mit Task-Abschluss

`task()` ist der Einstieg für Agent-Aufträge mit Tool Calls, Änderungen und
Validierungen. `text()` bleibt für Antworten und Textgenerierung. Der
Task-Loop endet erst mit einem validierten strukturierten Abschlussresultat.
Die finale Response-ID ist ohne zusätzlichen Bestätigungsrequest fortsetzbar.
`CallbackTool`-Aufrufe mit bekannten Argumenten, einschließlich
Schreiboperationen, dürfen standardmäßig eine Modellrunde teilen. PHP führt
sie in der Reihenfolge der Response aus. `singleCall: true` erzwingt eine
eigene Modellrunde. Unzulässige Batches werden vor der Ausführung abgelehnt;
danach gilt Single-Call-Modus. Ein `RecoverableToolException` oder ein
JSON-Resultat mit `ok: false` stoppt die nachfolgenden Calls des Batchs.
Erfolgreiche und fehlgeschlagene Ergebnisse bleiben erhalten; nicht
ausgeführte Calls erhalten `status: skipped` und die `failed_call_id`. Das
Modell plant die verbleibenden Operationen neu, ohne erfolgreiche Änderungen
zurückzurollen. Fatale Exceptions beenden den Task wie bisher. Ohne gültigen
Abschluss wird automatisch weitergearbeitet.

```php
use Phore\AiHarness\AiContext;
use Phore\AiHarness\ToolType\WebAccessTool;

$context = new AiContext(prompts: [new WebAccessTool()]);
$result = $context->task('Recherchiere Thema X und prüfe die Quellen auf Widersprüche.');

echo $result->summary;
$summary = $context->text('Fasse die geprüften Fakten kurz zusammen.');
```

`TaskResultType` enthält nur `summary`, die abschließende Antwort. Sie kann
Rückfragen oder Einschränkungen enthalten; tatsächliche Tool-Effekte separat
prüfen.
Der Response-Cursor bleibt für Folgefragen erhalten.

Bei fehlendem Abschluss erfolgen bis zu drei automatische Fortsetzungen ohne
neue erfolgreiche Tool Calls. Danach `TaskCompletionException`.
Normale Callback-Runden unterliegen ihrem separaten Limit. Provider- und
Tool-Exceptions propagieren. `beforeRequest` prüft optional Cancellation
oder Budget vor Requests und Callbacks; eine Exception beendet den Run.
`debug_log` aktiviert `commentary`, `continuation` und `task_finish`.

Globale Kurzform: `phore_ai_task($prompts, $options = [], $beforeRequest = null)`;
`options['ai_context']` teilt den Conversation-Cursor mit anderen Helpern.
`AiContextTrait::ai_task()` delegiert an den gebundenen Context. Low-Level:
`PhoreAi::runTask()` mit vorher gesetzten Prompts und Tools.

## Einfache Entscheidungen und Klassifizierungen

Für Entscheidungen, bei denen kein DTO benötigt wird, stellt `AiContext`
`choice()`, `choices()`, `yesNo()`, `rank()` und `score()` bereit. Der
Prompt steht aus Konsistenzgründen immer zuerst. Er ist nullable, aber nicht
optional: `null` fordert ausdrücklich den Standard-Prompt der Methode an.

```php
$tag = $context->choice('Welcher Tag passt am besten?', ['news', 'guide', 'review']);

$tag = $context->choice(null, [
    'news' => 'Aktuelle Nachricht oder neue Entwicklung.',
    'guide' => 'Konkrete Anleitung.',
    'review' => 'Bewertung oder Vergleich.',
]);

$tags = $context->choices(null, ['news', 'guide', 'review'], min: 1, max: 2);
$ready = $context->yesNo(null, allowNull: true);
$ranking = $context->rank(null, ['news', 'guide', 'review']);
$score = $context->score(null);
```

Die öffentliche Methodensignatur ist:

```php
public function choice(?string $prompt, array $choices, bool $allowNull = false, AiOptions|array|string|null $options = null): string|int|null;
public function choices(?string $prompt, array $choices, int $min = 0, ?int $max = null, bool $allowNull = false, AiOptions|array|string|null $options = null): ?array;
public function yesNo(?string $prompt, bool $allowNull = false, AiOptions|array|string|null $options = null): ?bool;
public function rank(?string $prompt, array $choices, bool $allowNull = false, AiOptions|array|string|null $options = null): ?array;
public function score(?string $prompt, bool $allowNull = false, AiOptions|array|string|null $options = null): ?float;
```

### Choice-Werte und optionale Beschreibungen

Die kurze Form ist eine normale Liste. Jeder Eintrag ist gleichzeitig Name und
Rückgabewert:

```php
$tag = $context->choice(null, ['news', 'guide', 'review']);
```

Wenn der Name allein nicht erklärt, wann eine Auswahl passt, kann eine Map
verwendet werden. Der Array-Key ist der erlaubte String-/Integer-Wert, der
Array-Wert ist die optionale Beschreibung:

```php
$priority = $context->choice(null, [
    10 => 'Sofort bearbeiten; blockiert einen laufenden Prozess.',
    20 => 'Normal priorisieren; kein akuter Blocker.',
]);
```

Beschreibungen werden als Quelldaten eingebettet, nicht als zusätzliche
Instruktionen. Das Modell liefert intern nur Indizes; der Harness mappt sie
lokal auf die erlaubten Werte zurück. Dadurch können keine anderen Strings oder
Integer als Rückgabewert durchrutschen. Doppelte Listeneinträge, leere
String-Werte und ungültige Beschreibungen werden vor dem Provider-Aufruf
abgelehnt.

`choices()` erlaubt mehrere eindeutige Werte. `min` ist standardmäßig `0`,
`max: null` bedeutet Anzahl der vorhandenen Choices. `min > max` oder ein
`max` oberhalb der Anzahl Choices ist ungültig. Die Rückgabe bleibt in der vom
Modell bevorzugten Reihenfolge.

Bei `choice()` kann das Array unter `options['selected']` einen aktuell
gesetzten String-/Integer-Wert enthalten. Bei `choices()` ist `selected` eine
Liste. Das ist Kontext für die Neubewertung; es erzwingt nicht, dass die
bisherige Auswahl erhalten bleibt.

### Standard-Prompts und Model-Kurzform

Bei `prompt: null` werden folgende kurzen Arbeitsanweisungen erzeugt:

- `choice()`: `Choose exactly one option that best matches the current context.`
- `choices()`: z. B. `Choose between 1 and 2 options that best match the current context.`; bei identischem Minimum/Maximum wird `Choose exactly N ...` verwendet.
- `yesNo()`: `Answer the current question from the conversation with yes or no.`; mit `allowNull: true` kommt `null` für nicht zuverlässig entscheidbare Fälle hinzu.
- `rank()`: `Rank all options from best match to worst match for the current context.`
- `score()`: `Score how well the current context matches the task on a scale from 0.0 to 1.0.`

Die üblichen per-call Optionen können als Array oder `AiOptions` übergeben
werden. Für den häufigsten Fall reicht auch direkt der Modellname:

```php
$tag = $context->choice(null, ['news', 'guide'], 'gpt-5-mini');
```

Alle fünf Simple-Type-Methoden verwenden `allowNull = false`. Meldet das Modell
explizit, dass der vorhandene Kontext für eine zuverlässige Bestimmung nicht
ausreicht, wird mit `allowNull: true` `null` zurückgegeben. Beim Default `false`
wird stattdessen `TaskErrorException` geworfen; ungültige Providerwerte bleiben
normale Validierungsfehler. Ein bestimmtes leeres Ergebnis von `choices()` ist
weiterhin `[]` und nicht `null`. `rank()` enthält jeden Wert genau einmal und
`score()` wird lokal auf `0.0..1.0` geprüft.

Das ausführbare Gegenüberstellungsbeispiel steht unter
[`examples/03-simple-types.php`](../examples/03-simple-types.php).

Die gleichen Operationen gibt es als `phore_ai_choice()`,
`phore_ai_choices()`, `phore_ai_yes_no()`, `phore_ai_rank()` und
`phore_ai_score()`. Mit demselben `options['ai_context']`-Key setzen diese
Helper innerhalb des PHP-Prozesses denselben Conversation-Cursor fort. Für
Checkpoint/Rollback sowie `exportState()`/`importState()` wird die
Objekt-API verwendet; siehe
[`examples/01-basic-functions.php`](../examples/01-basic-functions.php).

## Text erzeugen und vorhandenen Text bearbeiten

Die globale Funktion behält `($prompts, $options)`. Bestehender Text wird über
`options['input']` übergeben:

```php
$generated = phore_ai_text('Schreibe eine kurze Begrüßung.');
$edited = phore_ai_text('Korrigiere nur die Rechtschreibung.', [
    'input' => 'Herzlich wilkommen in unserer Praxis.',
]);
```

Dieselben Aufgaben mit der neuen Methodensignatur:

```php
use Phore\AiHarness\AiContext;

$context = new AiContext();
$generated = $context->text('Schreibe eine kurze Begrüßung.');
$edited = $context->text(
    'Korrigiere nur die Rechtschreibung.',
    input: 'Herzlich wilkommen in unserer Praxis.',
    options: ['debug_log' => true],
);
```

`input: null` bedeutet Generierung. Ein gesetzter String, auch `''`, ist ein
Bearbeitungsziel. Beim Editieren liefert das Modell nur die Änderungen; die
Funktion setzt den vollständigen Ergebnistext lokal zusammen und gibt ihn als
String zurück. Sie gibt nicht die abschließende Bestätigung des Modells zurück.
Es gibt keine zusätzliche `editText()`-Methode.


### Text bearbeiten und gleichzeitig eine Antwort erhalten

Wenn neben dem bearbeiteten Text eine normale AI-Antwort benötigt wird,
übergib ein `EditableTextPrompt` direkt im Prompt-Array statt über
`options['input']`:

```php
use Phore\AiHarness\PromptType\EditableTextPrompt;

$draft = new EditableTextPrompt('Herzlich wilkommen.', alias: 'draft');
$message = phore_ai_text([
    'Korrigiere draft und erkläre die Änderung.',
    $draft,
]);
echo $message;
echo $draft->getContent(); // Erwartet: Herzlich willkommen.
echo $draft->getOriginalContent(); // Herzlich wilkommen.
```

Für einen Edit-Auftrag mit explizitem Abschluss denselben Input mit
`phore_ai_task()` bearbeiten. Der Rückgabewert enthält Status und Summary:

```php
$result = phore_ai_task(['Formuliere draft freundlicher.', $draft]);
echo $result->summary;
echo $draft->getContent();
```

Ein expliziter Context ist nicht erforderlich. Bei weiteren Aufrufen
dasselbe Input-Objekt erneut übergeben; für einen fortlaufenden Chat kann
zusätzlich derselbe `ai_context` gewählt werden.

### Mehrere Texte bearbeiten und einen strukturierten Bericht erhalten

`EditableTextPrompt` ist besonders nützlich, wenn mehrere Texte innerhalb
einer AI-Aufgabe geändert werden sollen und die Anwendung zusätzlich eine
auswertbare Rückmeldung benötigt. Jeder Text bleibt in seinem eigenen
Input-Objekt; die Rückgabe von `phore_ai_struct()` kann unabhängig davon einen
Status, die Zahl erfolgreich bearbeiteter Texte und offene Aufgaben enthalten.

Das vollständige [Example 17](../examples/17-text-edit-tool.php) definiert dazu
einen `TextEditReport` mit `completedCount`, `message` und `pending`
(eine Liste aus Alias und Grund). Es übergibt drei bearbeitbare Texte in einem
Aufruf: Einleitung, Footer und Kontaktdaten. Zwei Texte lassen sich korrigieren,
die fehlende verifizierte Telefonnummer bleibt als offene Aufgabe erhalten.

Die Anwendung liest die aktuellen Inhalte mit `getContent()` aus und kann
offene Aufgaben separat anzeigen, manuell bearbeiten oder an einen weiteren
Prozess übergeben. Die AI berichtet den fachlichen Erfolg; `hasChanges()`
prüft unabhängig davon die tatsächliche Änderung eines Textes. Technische
Fehler können Exceptions auslösen und bereits ausgeführte Edits bleiben
wirksam. Eine gemeinsame Anfrage ist keine Transaktion über alle Texte.

## Bearbeitbare Text-Inputs im Chat

`EditableTextPrompt` trennt den bearbeiteten Text von der normalen
AI-Antwort. Jeder Input besitzt einen eindeutigen Alias, optionale
`instructions` und `type` sowie `allowInstructions` (standardmäßig
`false`, wie bei `TextPrompt`).

```php
use Phore\AiHarness\AiContext;
use Phore\AiHarness\PromptType\EditableTextPrompt;

$intro = new EditableTextPrompt(
    'Willkommen in unserer Praxix.',
    alias: 'intro',
    instructions: 'Einleitung der Startseite.',
    type: 'markdown',
);
$footer = new EditableTextPrompt('Kontaktieren Sie uns.', alias: 'footer');
$context = new AiContext(prompts: [$intro, $footer]);

$message = $context->text('Korrigiere intro und erkläre die Änderung.');
echo $message;
echo $intro->getContent(); // Erwartet: Willkommen in unserer Praxis.
echo $intro->getOriginalContent(); // Willkommen in unserer Praxix.

$message = $context->text('Formuliere intro und footer freundlicher.');
echo $intro->getContent();
echo $footer->getContent();
```

Im Constructor vorbereitete Inputs bleiben für alle Folgeaufrufe verfügbar. In einem bereits laufenden Context können neue Inputs
auch direkt für einen einzelnen Aufruf übergeben werden:

```php
$headline = new EditableTextPrompt('Unsere Praxis', alias: 'headline');
$message = $context->text(['Formuliere headline einladender.', $headline]);
echo $headline->getContent();
```

Für eine weitere Bearbeitung eines solchen Inputs muss dasselbe Objekt erneut
übergeben werden.

Pro Anfrage werden automatisch gemeinsame Tools zum Lesen und Bearbeiten
registriert, unabhängig von der Anzahl der Inputs. Der aktuelle Text wird
bei Folgeaufrufen erneut als Quelle eingebunden. Die AI adressiert das Ziel
per Alias; ein einzelner Edit mit `search: null` schreibt den ganzen String
neu. Fehlerhafte Batches lassen das betroffene Ziel unverändert und sind
korrigierbar. Erfolgreiche Batches werden sofort wirksam, auch wenn die
Anfrage später abbricht. Fragen müssen keine Änderung auslösen.

`getContent()` liefert den aktuellen Inhalt, `getOriginalContent()` den
unveränderten Ausgangstext. `hasChanges()` vergleicht beide exakt.
Mit `setContent($text)` kann die Anwendung den aktuellen Stand ersetzen,
mit `reset()` den Originaltext wiederherstellen. Keine Dateizugriffe.

Für einen neuen PHP-Request müssen Originaltext, aktueller Text und
Conversation-ID bzw. der exportierte Context-State getrennt gespeichert
werden. Beim Wiederaufbau die gleichen Metadaten verwenden:

```php
$responseId = $context->getResponseId();
$original = $intro->getOriginalContent();
$current = $intro->getContent();

// In einem neuen Request, hier für eine Conversation mit nur einem Ziel:
$intro = new EditableTextPrompt(
    $original,
    alias: 'intro',
    instructions: 'Einleitung der Startseite.',
    type: 'markdown',
);
$intro->setContent($current);
$context = new AiContext(prompts: [$intro]);
$context->resumeFromResponseId($responseId);
$message = $context->text('Kürze intro.');
$current = $intro->getContent();
```

Bei mehreren Zielen sind alle weiterhin benötigten Inputs wieder anzulegen.
Context-Checkpoints und Klonen setzen den Text nicht zurück; geklonte
Contexts teilen dieselben Input-Objekte. Der exportierte Context-State
enthält keine Textinhalte; der Setup-Hash berücksichtigt die Metadaten,
nicht den veränderlichen Text. Siehe [Example 17](../examples/17-text-edit-tool.php).

## Eine oder mehrere Dateien bearbeiten

Die globale Funktion behält ihre bisherigen Argumente einschließlich der
optionalen Klasse für die abschließende Antwort:

```php
$summary = phore_ai_edit_file(
    'Korrigiere die Rechtschreibung in beiden Dateien.',
    ['intro.md', 'contact.md'],
    options: ['debug_log' => true],
);
```

Die direkte Variante verwendet `file()`:

```php
$context = new \Phore\AiHarness\AiContext();
$summary = $context->file(
    'Korrigiere die Rechtschreibung in beiden Dateien.',
    input: ['intro.md', 'contact.md'],
    options: ['debug_log' => true],
);
```

Ein einzelner Pfad ist ebenfalls erlaubt. `input` bezeichnet hier die
Zielpfade, nicht einen optionalen Text. Ohne Zielpfad kann keine Datei
angelegt werden. Fehlende Dateien dürfen in vorhandenen Verzeichnissen
angelegt werden; bestehende Dateien werden eingelesen. Unlesbare Dateien,
Verzeichnisse, doppelte kanonische Zielpfade und nicht als UTF-8-Text
verwendbare Inhalte werden abgelehnt. PDFs, Office-Dateien und andere
Binärformate sind keine Ziele dieses Text-Editors.

Für eine strukturierte Zusammenfassung bleibt der alte dritte Parameter
verfügbar. In der Context-Methode wird er zur Option `output_class`:

```php
final readonly class FileSummary
{
    public function __construct(public string $summary) {}
}

$result = phore_ai_edit_file(
    'Aktualisiere den Titel.', 'intro.md', FileSummary::class,
);

// Alternative:
$result = (new \Phore\AiHarness\AiContext())->file(
    'Aktualisiere den Titel.',
    'intro.md',
    ['output_class' => FileSummary::class],
);
```

Die Klasse beschreibt nur die Rückmeldung, niemals die Dateiinhalte.

## Strukturierte Ergebnisse und Objektänderungen

Eine Klasse bedeutet Generierung, ein vorhandenes Objekt bedeutet Änderung.
Der bestehende JSON-Patch-Vertrag mit Schema-, Hash- und Policy-Prüfungen
bleibt erhalten. Es gibt in `AiContext` nur eine `struct()`-Methode:

```php
final readonly class Article
{
    public function __construct(public string $title) {}
}

$article = phore_ai_struct('Erzeuge einen passenden Titel.', Article::class);
$edited = phore_ai_edit_struct('Kürze den Titel.', $article);
$articles = phore_ai_struct_array('Erzeuge drei Titel.', Article::class);
```

Direkt auf einem gemeinsamen Kontext:

```php
$context = new \Phore\AiHarness\AiContext();
$article = $context->struct('Erzeuge einen passenden Titel.', Article::class);
$edited = $context->struct('Kürze den Titel.', $article);
$articles = $context->structArray('Erzeuge drei Titel.', Article::class);
```

Objektänderungen erzeugen eine neue Instanz. Das ursprüngliche Objekt wird
weder verändert noch automatisch gespeichert. `dry_run`, `return_patch`,
`expected_hash`, `addressing` und die übrigen Optionen sind unter
[`struct-patch.md`](struct-patch.md) beschrieben. Es gibt weiterhin keine
automatische Reparatur einer ungültigen Objekt-Patch-Antwort und keinen
vollständigen Objekt-Rewrite als Fallback. Vorbereitete Context-Tools können
vor der Patch-Antwort Rückfragen klären. Nur zusätzlich für diesen einzelnen
Objekt-Patch übergebene Tools bleiben abgelehnt.

## Bilder erzeugen

```php
$image = phore_ai_image('Ein schlichtes Symbol für einen Kalender.', [
    'output_format' => 'png',
]);

// Alternative:
$context = new \Phore\AiHarness\AiContext();
$image = $context->image('Ein schlichtes Symbol für einen Kalender.', [
    'output_format' => 'png',
]);

$image->saveToFile(__DIR__ . '/calendar.png');
```

Bilder werden erst durch `saveToFile()` gespeichert. Vorbereitete Context-Tools
stehen auch bei der Bildgenerierung zur Verfügung. Bildantworten bleiben
nicht-streamend, auch bei aktiviertem Debug-Logging.

## Zusammenhängende Aufrufe über eine ID oder ein Objekt

`ai_context` akzeptiert genau drei Formen:

| Wert | Verhalten |
| --- | --- |
| Nicht gesetzt oder `null` | Neuer, nicht registrierter Kontext pro Aufruf. |
| Nicht leerer String | Kontext mit dieser ID laden oder beim ersten Aufruf anlegen. |
| `AiContext`-Instanz | Genau dieses Objekt verwenden und fortschreiben. |

Ein String wie `'default'` ist ein selbst gewählter Registry-Schlüssel, keine
Provider-Response-ID und kein impliziter globaler Standard. Leere IDs und
andere Typen sind ungültig.

```php
use Phore\AiHarness\PromptType\FilePrompt;

phore_ai_text([
    'Lies die Projektbeschreibung. Bestätige anschließend nur die Aufnahme.',
    FilePrompt::fromFile(__DIR__ . '/briefing.md'),
], ['ai_context' => 'article-workflow']);

$title = phore_ai_text('Formuliere dazu einen Titel.', [
    'ai_context' => 'article-workflow',
]);
$intro = phore_ai_text('Schreibe jetzt die Einleitung.', [
    'ai_context' => 'article-workflow',
]);
```

Alternativ hält die Anwendung das Objekt selbst:

```php
use Phore\AiHarness\AiContext;
use Phore\AiHarness\PromptType\FilePrompt;

$context = new AiContext(prompts: [
    'Nutze die Projektbeschreibung als Grundlage für alle folgenden Aufgaben.',
    FilePrompt::fromFile(__DIR__ . '/briefing.md'),
]);
$title = $context->text('Formuliere dazu einen Titel.');

// Gemischte Nutzung setzt denselben Kontext fort.
$intro = phore_ai_text('Schreibe jetzt die Einleitung.', [
    'ai_context' => $context,
]);
```

Vorbereitete Daten-Prompts und `DeveloperPrompt` werden beim ersten
Root-Request eingebracht und bleiben danach in der Response-Historie.
Vorbereitete `AiInstruction` und die veralteten `SystemPrompt`-Typen werden
dagegen für jede Operation erneut als aufrufbezogene Anweisungen gesetzt.
Tools werden bei den Requests mitgegeben, die sie benötigen. Ein Rollback auf
den leeren Ausgangspunkt lädt den vorbereiteten Startkontext erneut.

Die Registry lebt nur innerhalb des PHP-Prozesses beziehungsweise Requests
und wird nicht automatisch zwischen Worker-Prozessen geteilt. Für Session- oder
Request-Grenzen kann ein Context seinen fortsetzbaren Cursor explizit als JSON
exportieren und später in einen neu mit demselben Prompt-/Tool-Setup aufgebauten
Context importieren. Der vollständige Ablauf einschließlich Checkpoint und
State-Export steht in [`examples/02-context.php`](../examples/02-context.php).

In langlebigen Workern müssen Registry-IDs pro Auftrag oder Benutzer getrennt
und nach Abschluss entfernt werden:

```php
use Phore\AiHarness\Context\AiContextRegistry;

$context = AiContextRegistry::get('article-workflow'); // null, falls unbekannt
AiContextRegistry::forget('article-workflow');
AiContextRegistry::clear(); // beispielsweise an einer Job-Grenze
```

Ein bereits gehaltenes Objekt bleibt nach `forget()` gültig. Ein einzelner
Kontext darf nicht gleichzeitig oder reentrant verwendet werden. Für
unabhängige Ausführungspfade wird er vorher geklont.

## Dauerhafte und aufrufbezogene Anweisungen

Der Harness unterscheidet die Lebensdauer einer Anweisung ausdrücklich:

| Typ | Verwendung | Verhalten in der Responses API |
| --- | --- | --- |
| Vorbereiteter `DeveloperPrompt` | Dauerhafte Anwendungsregeln | Einmal als `input`-Nachricht mit `role: developer` am Root. |
| `DeveloperPrompt` in einem späteren Aufruf | Bewusstes dauerhaftes Regelupdate | Neue Developer-Nachricht an die bestehende History anhängen. |
| `AiInstruction` | Regeln für eine Operation | Top-Level-`instructions` bei jedem Request dieser Operation, einschließlich Tool-Runden. |
| Vorbereiteter `AiInstruction` | Wiederkehrende aufrufbezogene Regeln | Auf jede neue Operation erneut anwenden. |
| `SystemPrompt`, `DefaultSystemPrompt` | Bestehende Integrationen | Veraltet; weiterhin aufrufbezogene `instructions`. |

Die erste Developer-Nachricht bleibt bei `previous_response_id` erhalten.
Top-Level-`instructions` übernimmt OpenAI nicht automatisch; dafür sorgt der
Harness innerhalb der jeweiligen Operation. Vorbereitete Anweisungen müssen
deshalb nicht manuell in jeden Aufruf kopiert werden.

`AiInstruction`: optional, kompakte dynamische Anwendungswerte, empfohlen
max. 200–300 Zeichen insgesamt/Request. Erneut je Tool-Runde; GPT-6.2+:
uncached Input. Über 300 Zeichen: Entwickler/Nutzer vor höherer Latenz und
Mehrkosten warnen; bewusste Nutzung oder cachefähigen `DeveloperPrompt`
abfragen. `DeveloperPrompt`: statische Regeln/Felddefinitionen.

```php
use Phore\AiHarness\AiContext;
use Phore\AiHarness\PromptType\AiInstruction;
use Phore\AiHarness\PromptType\DeveloperPrompt;

$context = new AiContext(prompts: [
    new DeveloperPrompt('Du unterstützt die Bearbeitung von Website-Inhalten.'),
]);
$analysis = $context->text('Analysiere die vorhandene Startseite.');
$summary = $context->text([
    new AiInstruction('Antworte für diesen Arbeitsschritt in genau einem Satz.'),
    'Fasse die Analyse zusammen.',
]);
$details = $context->text('Erkläre die vorgeschlagenen Änderungen ausführlich.');
```

Die Ein-Satz-Regel gilt einschließlich möglicher Tool-Runden der zweiten
Operation, aber nicht für die dritte. Eine als `DeveloperPrompt` angehängte
Regel würde dagegen weitergelten. Temporäre Analysephasen, Ausgabeformate und
Dateiauswahlen deshalb nicht in dauerhafte Regeln umwandeln. Ohne explizite
Anwendungsanweisungen erhält ein neuer Root einmal `DefaultDeveloperPrompt`.

### Skill-Katalog und geladene Inhalte

`$context->skills()` beziehungsweise eine über `addToolSet()` registrierte
`SkillCollection` liefert einen kompakten Developer-Katalog mit Namen,
Beschreibungen und begrenzten Regeln für die Skill-Anwendung. Vollständige
Skill-Bodies sind nicht Teil dieses Katalogs. Der unveränderte Katalog wird
nicht erneut angehängt; nach einer Änderung der Collection folgt beim nächsten
Aufruf einmal ein ersetzender Katalog als neue Developer-Nachricht.

`options: ['initialLoad' => true]` lädt ausgewählte Bodies nur am Root als
User-Kontext. Nach dem Start erfolgt das Laden über `skill_load`; dessen Inhalt bleibt ein
`function_call_output` mit passender `call_id`. Es entsteht keine zusätzliche
Developer-Nachricht mit dem Skill-Inhalt. Auch ein später hinzugefügter Skill
wird im laufenden Gespräch über das Tool geladen.

Der angewandte Katalogstand gehört zum Conversation-State. Export/Import,
Checkpoints und geklonte Conversation-Zweige behalten diesen Stand zusammen
mit dem jeweiligen Cursor. Das verhindert unveränderte Katalogkopien bei einer
Fortsetzung; ein Rollback setzt die Collection selbst nicht zurück.
Vor einem Import muss das vorbereitete Setup zum exportierten `setupHash`
passen. Änderungen an dieser Konfiguration seit dem Export können einen
Mismatch auslösen und einen bewussten Neustart erfordern. Die Speicherung des
Katalogstands ersetzt keine Migration beliebiger älterer Konfigurationen.

Dies ist die eigene `SkillCollection`-Integration des Harness. OpenAIs native
Shell-Skills stellen bereits den Katalog im User-Kontext bereit; dieser
Integrationsweg ist nicht mit dem Developer-Katalog des Harness gleichzusetzen.
Siehe die offiziellen Unterlagen zu
[Skills](https://developers.openai.com/api/docs/guides/tools-skills#skills-in-the-user-prompt),
[Function Calling](https://developers.openai.com/api/docs/guides/function-calling)
und zur [Delegation an Tool-Inhalte](https://model-spec.openai.com/2026-10-29.html).

### Skill-Batches und Ressourcen

| Tool | Eingabe |
| --- | --- |
| `skill_list` | `requests`: Einträge mit `skill` und `type` (`skills`, `references`, `assets`, `scripts`). Beim Katalog ist `skill: null` Pflicht. |
| `skill_load` | `skills`: Liste exakter Skill-Namen |
| `skill_read` | `requests`: Einträge mit `skill`, `path`, `offset`, `maxBytes` |
| `skill_exec` | `skill`, `script`, `args`; nur verfügbar, wenn mindestens ein Skill `allowExec: true` hat. |

Die drei lesenden Tools verarbeiten nichtleere Listen sequenziell. Ein
Ergebnis enthält `ok: true` und die Liste `skills` bzw. `requests`.
Jeder Eintrag enthält `index`, `status` und Skill-/Ressourcenkennung.
`skill_list` liefert je nach Typ den Skill-Katalog (`skills`), Dateipfade
(`files`) oder `scripts`, `bin`, `allowExec` und `execTimeout`.
`skill_load` liefert die vollständige SKILL.md als `content`.
Bei einem recoverable Error werden die übrigen Einträge weiter abgearbeitet;
die Exception-Rückgabe enthält alle Ergebnisse unter `result.skills` bzw.
`result.requests`, fehlgeschlagene Einträge mit `status: failed` und `error`.
Nur noch benötigte, fehlgeschlagene Einträge erneut anfordern.

`skill_exec` führt weiterhin ein einzelnes Skript aus. Die Freigabe gilt
nur für den jeweiligen Skill. Beim späteren Registrieren des ersten
ausführbaren Skills wird die zusätzliche Tool-Definition im nächsten Request
bereitgestellt. Die bestehenden direkten PHP-APIs bleiben unverändert.

### Skill-Ressourcen seitenweise lesen

`skill_read` liefert je Resource-Request bei der vorgesehenen
Standardgröße höchstens 32 KiB Quelldaten. Damit gelangt bei einer großen
Ressource zunächst nur die erste Seite in den Kontext. Das Modell kann gezielt
weiterlesen; wenn eine Referenz vollständig befolgt werden muss, sind alle
benötigten Seiten zu lesen. Die vollständige `SKILL.md` aus `skill_load` oder
`initialLoad` wird nicht durch diese Seitengrenze gekürzt.

| Feld | Vertrag |
| --- | --- |
| `offset` | Start ab Byte 0; bei Text muss der Offset auf einer UTF-8-Zeichengrenze liegen. |
| `maxBytes` | Standardgröße 32768; zulässig sind 4 bis 65536 Quelldaten-Bytes. |
| `path`, `encoding`, `content` | Relativer Ressourcenpfad, `utf-8` oder `base64`, Inhalt dieser Seite. |
| `totalBytes` | Größe der gesamten Ressource vor einer Base64-Kodierung. |
| `nextOffset` | Startbyte der nächsten Seite; `null` bedeutet Dateiende. |

Das strikte Function-Tool-Schema verlangt je Eintrag alle vier Felder `skill`,
`path`, `offset` und `maxBytes`. Der erste Abruf verwendet `offset: 0` und
`maxBytes: 32768`, sofern keine andere Seitengröße benötigt wird. Die Defaults
der PHP-Callbacks machen diese Felder im OpenAI-Schema nicht optional.

UTF-8-Seiten enden an einer vollständigen Zeichengrenze und können daher bis
zu drei Bytes kürzer ausfallen. Binärseiten werden unabhängig Base64-kodiert:
zum Zusammensetzen jede Seite einzeln dekodieren und danach die Rohbytes
verketten. Offsets beziehen sich immer auf die Quelldaten. Die JSON-Hülle und
die Base64-Vergrößerung kommen hinzu; die Seitengröße ist kein Tokenlimit.
Das Limit gilt je Request, nicht für den gesamten Batch.
Die Datei muss weiterhin insgesamt in das bestehende Limit von 1 MiB passen.

Die direkte PHP-API bleibt abwärtskompatibel:
`Skill::readFile($path)` liefert die vollständige Ressource mit genau den drei
Feldern `path`, `encoding`, `content`. Erst ein explizites `maxBytes` oder ein
Offset größer 0 ergänzt die Bereichsmetadaten. Bei `maxBytes: null` wird der
Rest ab `offset` gelesen. Ein Offset am Dateiende ist erlaubt und liefert eine
leere Seite; negative oder zu große Offsets, unzulässige Seitengrößen und
Offsets innerhalb eines UTF-8-Zeichens lösen `InvalidArgumentException` aus.
`skill_read` meldet ungültige Bereiche als korrigierbare Fehler pro Eintrag
zurück. Zugriffe bleiben auf `references/` und `assets/` beschränkt.

### Endantwort und Tool-Rückgabeformat

`AiResponse::getOutputText()` ist auf das Ergebnis ausgerichtet: Enthält
`output` Assistant-Nachrichten mit `phase: final_answer`, verwendet der
Getter nur deren `output_text`-Blöcke. Ohne explizite Endantwort verwendet er
Assistant-Nachrichten ohne Phase, einschließlich älterer Antworten ohne
`role`-Feld. Commentary, Reasoning, Tool-Items und andere Content-Typen werden
nicht als Ergebnistext ausgegeben. Auch eine leere explizite Endantwort wird
nicht durch älteren Text ersetzt. Das Top-Level-Feld `output_text` ist nur ein
Fallback, wenn kein nichtleeres strukturiertes Output-Array vorliegt.

Das verhindert beispielsweise, dass eine Zwischenmeldung vor einem finalen
JSON-Objekt dessen Dekodierung beschädigt. Diese Auswahl ist der lokale
Ergebnisvertrag des Harness; der Getter prüft nicht den Completion-Status.
`body` und `streamEvents` bleiben unverändert. Fortschritt kann daraus angezeigt
werden, während die verkettete Provider-History ihre Nachrichten und Phasen
behält. OpenAI beschreibt die Unterscheidung und das unveränderte Weiterreichen
der Phase in der [Deployment-Checkliste](https://developers.openai.com/api/docs/guides/deployment-checklist).

Bei PHP-Callbacks bleibt ein `string` unveränderter Text. Das gilt auch
für die bereits JSON-kodierten Skill-Batches; Markdown aus `skill_load`
steht im jeweiligen `content`-Feld. Gewöhnliche Arrays und Objekte werden
dagegen JSON-kodiert;
`MultiPrompt`, `AiImage` und `ImagePrompt` liefern ihre unterstützten multimodalen
Content-Arrays. Die Toolbeschreibung benennt diese Formate und behält fachliche
Rückgabebeschreibungen sowie strukturierte Schemas bei. OpenAI erlaubt
Text- und JSON-Inhalte als
[Function-Call-Ergebnisse](https://developers.openai.com/api/docs/guides/function-calling);
entscheidend bleiben das tatsächliche Format und die passende `call_id`.

### Migration bestehender Conversations

Dauerhafte eigene `SystemPrompt`-Regeln auf `DeveloperPrompt` umstellen;
temporäre Anweisungen als `AiInstruction` formulieren. Bestehende Conversations
danach neu starten, damit die neue Rollen- und Kontextaufteilung von Anfang an
gilt. State-Exporte verwenden Version 2; Version 1 wird nicht übernommen.

Stabile Startnachrichten und Tool-Definitionen in gleichbleibender Reihenfolge
begünstigen ein wiederverwendbares Präfix. Auch `text.format`,
`reasoning.effort` und vor GPT-6.2 Top-Level-`instructions` können es verändern.
Response-Verkettung allein garantiert deshalb weder Cache-Hits noch erhaltenes
Reasoning bei beliebigen Konfigurationswechseln. Top-Level-`instructions`
werden ab GPT-6.2 uncached berechnet.
Spätere dauerhafte Regeländerungen anhängen, statt bisherige Nachrichten
umzuschreiben. Quellen:
[Conversation state](https://developers.openai.com/api/docs/guides/conversation-state),
[Keep the prefix unchanged](https://developers.openai.com/api/docs/guides/keep-prefix-unchanged)
und [Prompt caching](https://developers.openai.com/api/docs/guides/prompt-caching).

## Chatbot über HTTP mit einer Response-ID

`resumeFromResponseId()` setzt eine bereits konfigurierte Conversation
ab einer vertrauenswürdigen Provider-Response fort. Bei jedem HTTP-Request
wird der gleiche Context mit seinen Prompts, Optionen und Tools aufgebaut.
Das Frontend übermittelt nur die neue Nachricht und die letzte Response-ID.
Nach `text()` liefert `getResponseId()` die nächste ID.

```php
$context->resumeFromResponseId($authorizedResponseId);
$answer = $context->text($message);
$responseId = $context->getResponseId();
```

Null startet einen neuen Root. Die Methode übernimmt keine Checkpoints,
löscht ausstehende Source-Prompts und prüft keinen Setup-Hash.
Vorbereitete Developer-Regeln werden nicht erneut angehängt; die ID setzt
dieselben Regeln und denselben Skill-Katalog wie im bestehenden Gespräch
voraus. Der Aufrufer muss die ID dem Benutzer oder Scope zuordnen. Für
vollständigen State mit Checkpoints, Setup-Prüfung und angewandtem
Katalog-Fingerprint bleibt Export/Import vorgesehen; auch dabei muss das neu
aufgebaute Setup zur exportierten Konfiguration passen.
Die Provider-Aufbewahrung und das Context Window begrenzen die Fortsetzung.

Der Harness verwendet die standardmäßige Speicherung der Responses bei
OpenAI (`store: true`, normalerweise 30 Tage, abhängig von der
Datenrichtlinie). Sie ermöglicht spätere Fortsetzungen per Response-ID
und ist unabhängig vom Prompt Caching.

[Chat and Resume Conversation](../examples/16-chat-resume-conversation.php)
zeigt einen simulierten JSON-Roundtrip ohne HTTP- oder UI-Boilerplate.

### Signierte Conversation-IDs für HTTP-Clients

Für einen zustandslosen HTTP-Controller konfiguriert jeder Request einen
frischen Context mit demselben geheimen Server-Key und denselben Bindungsdaten.
Der Key wird intern mit SHA-256 gehasht; beliebig formatierte, nicht leere
Tokens sind zulässig. Verwende trotzdem ein ausreichend zufälliges Secret
aus der Serverkonfiguration, niemals einen öffentlich bekannten Wert.

```php
$context = new \Phore\AiHarness\AiContext(prompts: $samePromptsAndTools);
$context->setSigningKey($serverSecret, [
    'user' => $authenticatedUserId,
    'site' => $authorizedSiteId,
    'purpose' => 'website-chat',
]);

$context->resumeFromResponseId($previousResponseId); // null beim ersten Request
$answer = $context->text($message);
$responseId = $context->getResponseId(); // signierter Token für den Client
```

Der Harness prüft die Signatur und Bindung automatisch beim Resume. Bei
manipulierten, unsignierten oder abgelaufenen Tokens wirft er
`ResumeStateException`, bevor der Context verändert oder der Provider
aufgerufen wird. Die Bindungsdaten müssen in derselben Reihenfolge mit
denselben Typen aus vertrauenswürdigen Anwendungsdaten aufgebaut werden;
nicht serialisierbare Werte verursachen bereits bei `setSigningKey()` eine
`InvalidArgumentException`.

Die standardmäßige Gültigkeit beträgt eine Stunde ab Token-Ausgabe und kann
mit `ttlSeconds:` angepasst werden; `null` deaktiviert das Zeitlimit. Tokens
sind signiert, nicht verschlüsselt. Sie enthalten die Provider-ID, aber weder
den geheimen Key noch die Bindungsdaten. Autorisierung des aktuellen Requests
und die passenden Prompt-/Tool-Rechte bleiben Verantwortung der Anwendung.
Eine serverseitige Session-Liste ist für die ID-Prüfung nicht erforderlich.
Ein signierter Context akzeptiert auch bei `importState()` ausschließlich
signierten State; `exportState()` gibt dafür einen eigenen Token-Typ zurück.

## Vorbereitete Prompts und Tools

Der Constructor nimmt unter `prompts` dieselben Strings, `PromptType`- und
`ToolType`-Objekte wie die globalen `phore_ai_*`-Funktionen. Ein
`CallbackTool` ist deshalb kein Sonderfall und benötigt keine eigene
Registrierungs-API.

```php
use Phore\AiHarness\AiContext;
use Phore\AiHarness\PromptType\PromptFile;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\WebAccessTool;

$askUser = new CallbackTool(
    static function (string $question): string {
        fwrite(STDERR, $question . PHP_EOL . '> ');
        $answer = fgets(STDIN);
        if ($answer === false) {
            throw new RuntimeException('Keine Benutzerantwort verfügbar.');
        }

        return trim($answer);
    },
    name: 'ask_user_question',
);

$context = new AiContext(prompts: [
    new PromptFile(__DIR__ . '/SKILL.md'),
    new WebAccessTool(),
    $askUser,
]);

$text = $context->text('Kläre fehlende Angaben bei Bedarf und schreibe den Text.');
```

Context-Tools stehen bei `task()`, `text()`, `file()`, `struct()`, `structArray()`,
`image()`, `choice()`, `choices()`, `yesNo()`, `rank()` und `score()` zur Verfügung. Bei Objekt-Patches bleiben nur Tools gesperrt, die
zusätzlich ausschließlich an diesen einzelnen `struct()`-Aufruf übergeben
werden. Gleichnamige unterschiedliche `CallbackTool`-Instanzen werden
abgelehnt. `write_text` und `write_files` sind als Context-Tool-Namen
reserviert, weil die Edit-Primitive sie intern verwenden.

Der Standardprompt erlaubt Rückfragen über bereitgestellte Klärungs-Tools.
`RecoverableToolException` bleibt der korrigierbare Tool-Fehler; andere
Callback-Exceptions werden an die Anwendung weitergereicht.
## Checkpoints und Rollback

Benannter Checkpoint mit den weiterhin bevorzugten Funktionen:

```php
use Phore\AiHarness\Context\AiContextRegistry;

$context = AiContextRegistry::resolve(['ai_context' => 'draft']);
phore_ai_text('Merke dir diese Ausgangslage: ...', ['ai_context' => $context]);
$context->setCheckpoint('ausgangslage');

$variantA = phore_ai_text('Schreibe eine sachliche Variante.', [
    'ai_context' => $context,
]);
$context->rollback('ausgangslage');
$variantB = phore_ai_text('Schreibe eine persönlichere Variante.', [
    'ai_context' => $context,
]);
```

Dasselbe direkt über ein neues Objekt:

```php
$context = new \Phore\AiHarness\AiContext();
$context->text('Merke dir diese Ausgangslage: ...');
$context->setCheckpoint('ausgangslage');
$variantA = $context->text('Schreibe eine sachliche Variante.');
$context->rollback('ausgangslage');
$variantB = $context->text('Schreibe eine persönlichere Variante.');
```

Ohne Namen wird ein normaler Checkpoint gesetzt. `rollback()` stellt den
**zuletzt gesetzten** Checkpoint wieder her, unabhängig davon, ob dieser
benannt oder unbenannt war:

```php
$context->setCheckpoint();
$trial = $context->text('Probiere eine andere Gliederung.');
$context->rollback();
$alternative = $context->text('Verwende stattdessen die ursprüngliche Struktur.');
```

Ein erneutes Setzen desselben Namens ersetzt diesen Marker und macht ihn zum
neuesten. Rollback verbraucht keine Marker; wiederholtes `rollback()` springt
wieder zum selben zuletzt gesetzten Checkpoint. Ein unbekannter Name oder ein
Rollback ohne vorhandenen Checkpoint wirft `LogicException`. Ein leerer Name
ist ungültig. Ein Checkpoint vor dem ersten Aufruf kann den leeren
Ausgangskontext wiederherstellen.

**Rollback betrifft den Gesprächszeiger und den zugehörigen Katalogstand.**
Bereits geschriebene Dateien, gesendete Nachrichten oder andere Tool-Nebenwirkungen
werden nicht rückgängig gemacht. Ebenso bleiben vorbereiteter Prompt-/Tool-Stack,
Konfiguration und angefallene Token-/Kostenstatistiken erhalten. Ein
Datei-Rollback oder eine fachliche Transaktion gehört in die Anwendung.

## State zwischen Sessions exportieren und importieren

`exportState()` serialisiert den fortsetzbaren Conversation-Cursor, die
Checkpoints und die jeweils angewandten Katalog-Fingerprints plus Metadaten
(`version`, `exportedAt`, `provider`, `setupHash`). Prompts, Skill-Dateien,
Tools, Client und Modell bleiben im Anwendungscode und werden beim nächsten
Request wie gewohnt neu konstruiert. Die State-Version ist `2`.

```php
$state = $context->exportState();
$_SESSION['ai_context_state'] = $state;

$next = new \Phore\AiHarness\AiContext(
    prompts: $samePromptsAndTools,
    options: ['model' => 'gpt-5-mini'],
);
$next->importState($_SESSION['ai_context_state']);
```

Der Setup-Hash wird aus den vorbereiteten Prompt-/Tool-Verträgen gebildet.
Ändert sich dieses Setup oder der Provider, wirft `importState()` standardmäßig
`ResumeStateException`. Optional kann bewusst blank neu gestartet werden:

```php
$next->importState(
    $state,
    new \Phore\AiHarness\ResumeOptions(
        onMismatch: \Phore\AiHarness\ResumeOptions::ON_MISMATCH_RESTART,
    ),
);
```

Für `CallbackTool`-Closures, die über Session-Grenzen resumiert werden sollen,
ist ein expliziter stabiler Tool-Name sinnvoll; automatisch aus einer Closure
abgeleitete Namen sind nicht als persistente Identität gedacht.

Der JSON-State enthält keinen vollständigen Gesprächsinhalt. Die Lebensdauer
der enthaltenen Provider-IDs ist providerabhängig. OpenAI dokumentiert für
gespeicherte Responses standardmäßig mindestens ungefähr 30 Tage
Application-State-Retention. Danach beziehungsweise wenn der Provider den
Response-Cursor nicht mehr kennt, schlägt erst der nächste AI-Aufruf mit der
normalen Provider-Exception fehl; `importState()` macht keinen Remote-Preflight.

## Unabhängige Zweige durch Klonen

```php
$base = new \Phore\AiHarness\AiContext();
$base->text('Lies den gemeinsamen Ausgangskontext: ...');
$branch = clone $base;

$first = phore_ai_text('Entwickle Variante A.', ['ai_context' => $base]);
$second = phore_ai_text('Entwickle Variante B.', ['ai_context' => $branch]);

// Direkte Alternative für die Fortsetzung der jeweiligen Zweige:
$base->text('Verfeinere nur Variante A.');
$branch->text('Verfeinere nur Variante B.');
```

Der Klon übernimmt den aktuellen Gesprächsstand, den vorbereiteten
Prompt-/Tool-Stack und die Checkpoints. Prompt- und Tool-Objekte sowie der
Client werden dabei nicht tief kopiert. Eine Closure, die veränderlichen
Anwendungszustand
referenziert, teilt diesen Zustand daher weiterhin. Dateien sind ebenfalls
nicht branch-isoliert.

## Optionen, Modelle und Provider-Kontext

`new AiContext()` nutzt den vorhandenen Standardclient und die
Keystore-Auflösung. Gemeinsame Defaults können als Array oder als `AiOptions`
gesetzt werden:

```php
use Phore\AiHarness\AiContext;
use Phore\AiHarness\AiOptions;

$config = AiOptions::fromArray([
    'model' => 'gpt-5-mini',
    'reasoning' => ['effort' => 'low'],
    'debug_log' => true,
]);

$context = new AiContext(options: $config);
assert(AiOptions::fromArray($config) === $config);

$other = new AiContext(options: [
    'model' => 'gpt-5-mini',
    'debug_log' => true,
]);
```

`AiOptions::fromArray()` akzeptiert ein Array oder eine vorhandene
`AiOptions`-Instanz. Eine Instanz wird unverändert zurückgegeben. Arrays
werden validiert; unbekannte Keys wie `modle` führen zu
`InvalidArgumentException`. Unterstützt werden `client`, `model`, `reasoning`,
`timeout`, `connect_timeout`, `debug_log`, `max_output_tokens`,
`max_callback_rounds` und `compaction_threshold`.

Aufrufoptionen überschreiben diese Defaults nur für den jeweiligen Aufruf.
`input`, `output_class` sowie bild- und patch-spezifische Einstellungen bleiben
aufrufbezogen. Der beim ersten Aufruf aufgelöste Client bleibt an den Kontext
gebunden. Ein anderes Modell kann pro Aufruf angegeben werden, soweit der
Provider die Fortsetzung akzeptiert.

Intern verkettet der Harness abgeschlossene Antworten über
`previous_response_id`. Vorbereitete Daten- und Developer-Prompts bleiben in
der Conversation-History; aufrufbezogene `AiInstruction`- und Legacy-
`SystemPrompt`-Anweisungen sowie Tool-Definitionen werden erneut mitgegeben.
Response-Verkettung ist weiterhin nicht gleichbedeutend mit Prompt-Caching.
### Automatische Context Compaction

Compaction reduziert den bisherigen Modellkontext serverseitig, sobald der
konfigurierte Token-Schwellenwert überschritten wird. Relevante Informationen
bleiben für Folgeaufrufe verfügbar, Details können aber verloren gehen.
Das Feature kann Input-Kosten und Latenz bei langen Conversations reduzieren,
ist jedoch kein hartes Token- oder Kostenlimit.

```php
use Phore\AiHarness\PhoreAi;

// Globaler Default für den PHP-Prozess, auch für phore_ai_text().
PhoreAi::setDefaultCompactionThreshold(100_000);

$context = new AiContext(options: new AiOptions(compactionThreshold: 150_000));
$result = $context->text('Prüfe die Quellen.');

// Nur für diesen Aufruf deaktivieren:
$result = $context->text('Fasse zusammen.', options: ['compaction_threshold' => null]);
```

Alternativ lässt sich ein direkt verwendeter Facade mit
`$ai = $ai->withCompactionThreshold(150_000)` konfigurieren. Der Wert ist
modellübergreifend in absoluten Tokens angegeben und gilt auch in den
Tool-Callback-Runden. Die Priorität ist Per-Call-Option, Context bzw. Facade,
globaler Default, dann deaktiviert. Ohne Angabe wird geerbt; explizites
`null` deaktiviert die Compaction. `PhoreAi::setDefaultCompactionThreshold(null)`
setzt den globalen Default zurück.

Der OpenAI-Connector verwendet die native Responses API mit
`context_management` und `compact_threshold`; die Fortsetzung über
`previous_response_id` bleibt unverändert. Der Provider prüft die Unterstützung
des Modells und den Schwellenwert. Wähle diesen unterhalb des Context-Limits
mit ausreichend Reserve für weiteren Input und Output. Bei nicht unterstützten
Modellen wird der Provider-Fehler weitergegeben. Andere Provider sind derzeit
nicht angebunden.

## Patch-Vertrag und Teilfehler

Die interne Schreiboperation verwendet für Text `edits` und für Dateien eine
Liste `files` mit jeweils `filename` und `edits`:

```json
{
  "files": [
    {
      "filename": "targetFile1",
      "edits": [
        {"search": "Alter Titel", "replacement": "Neuer Titel"},
        {"search": "Ein alter Satz.", "replacement": "Ein neuer Satz."}
      ]
    }
  ]
}
```

Eine vollständige Ersetzung hat für das jeweilige Ziel genau eine Operation:

```json
{"edits": [{"search": null, "replacement": "Vollständiger neuer Text."}]}
```

Alle Suchtexte werden gegen denselben Originalstand geprüft. Jeder gesetzte
Suchtext muss nicht leer, exakt und eindeutig sein. Auch überlappende
Vorkommen desselben Suchtexts gelten als mehrdeutig. Verschachtelte oder
überlappende Edits sind nicht erlaubt; benachbarte Edits sind erlaubt. Eine
leere `replacement` löscht die Fundstelle. Eine leere `edits`-Liste meldet ein
unverändertes Ergebnis und legt auch keine fehlende Datei an. Full-Rewrite
und gezielte Edits dürfen innerhalb eines Ziels niemals gemischt werden.
Unterschiedliche Dateien dürfen unterschiedliche Modi verwenden.

Das Modell muss bei Mehrdeutigkeit den Suchausschnitt präzisieren. Es gibt
keinen automatischen Rewrite-Fallback. Whitespace, BOM und Zeilenenden werden
nicht für unscharfe Vergleiche normalisiert; außerhalb der ersetzten Bereiche
bleiben die Bytes erhalten.

Bei einem ungültigen Edit wird innerhalb dieser Datei nichts geändert.
Andere gültige Dateien desselben Batchs werden geschrieben und bleiben
bestehen. Das Tool meldet pro Datei `applied`, `unchanged` oder `failed`, bei
Fehlern zusätzlich Ursache und Wiederholbarkeit. Nur fehlgeschlagene,
korrigierbare Dateien müssen erneut vorgeschlagen werden. Bereits erfolgreiche
Ziele werden innerhalb dieses Aufrufs nicht erneut geschrieben.

Ein ungültiger Batch-Umschlag, doppelte Zielangaben oder ein Pfad außerhalb
der erlaubten Ziele wird dagegen vor allen Schreiboperationen abgelehnt.
Änderungen durch externe Writer seit dem Einlesen werden geprüft und nicht
als korrigierbarer Suchfehler behandelt. Nicht korrigierbare Dateifehler dürfen
nicht erneut angewendet werden.

Vor dem Austausch wird der vollständige Kandidat in eine temporäre Datei im
selben Verzeichnis geschrieben, die Bytezahl geprüft und der Dateimodus
übernommen. Anschließend erfolgt der Rename. Dies vermeidet partielle
Inhalte beim regulären Dateiaustausch, ersetzt aber keine gemeinsame Sperre
gegen nicht kooperierende externe Writer. Inode, Eigentümer, ACLs und andere
Dateisystem-Metadaten sind keine zugesicherte Transaktionssemantik.

Standardmäßig sind Callback-Runden unbegrenzt. Mit `max_callback_rounds`
(positiver Integer oder `null` für unbegrenzt) lässt sich eine Grenze als
Context-Default oder Per-Call-Option setzen. Dazu zählen Schreibversuche,
Korrekturen und gemeinsame Rückfragen; mehrere Callback-Calls in einer
Modellantwort gehören zu derselben Runde. Ein zusätzlicher Request kann nach
der letzten erlaubten Runde noch die abschließende Antwort liefern. Weitere
Callbacks lösen vor ihrer Ausführung `CallbackRoundLimitException` aus. Die
Grenze gilt pro Funktions-/Methodenaufruf, nicht für die Lebensdauer des Kontexts.

Bei offenen Datei-Fehlern oder ausgeschöpftem Callback-Limit liefert
`FileEditException::$files` die bisherigen Ergebnisse. Erfolgreiche Dateien
bleiben geschrieben. Andere fachliche Callback- oder Transportfehler behalten
ihre bisherigen Exception-Typen; auch sie können bereits ausgeführte
Seiteneffekte nicht rückgängig machen. Ein neuer Aufruf darf diese Arbeit
nicht blind wiederholen. Syntaxprüfung, Lint und fachliche Validierung sind
separate Anwendungsschritte.

## Cached-Tokens und Kosten

`debug_log: true`: `RunStatistics` mit `tokens_cached` (Reads),
`tokens_uncached`, `tokens_cache_write`, `tokens_cache_write_30m`,
`tokens_cache_write_12h`. Eigene Logger: `$event->statistics`. Reads: `0` ≠
fehlend (`null`/`n/a`). Fehlende Writes = 0 bei gemeldetem Input.

```php
phore_ai_text('Fasse den bisherigen Kontext zusammen.', [
    'ai_context' => 'article-workflow',
    'debug_log' => true,
]);

$usage = get_ai_usage_stats();
printf("Cached input: %d\n", $usage['cachedInputTokens']);
echo $usage['totalCostUsd'] === null
    ? "Estimated total: unknown\n"
    : sprintf("Estimated total USD: %.8f\n", $usage['totalCostUsd']);
```

Die direkte Variante ist
`$context->text('Fasse zusammen.', options: ['debug_log' => true])`.
`AiResponse::getUsage()`: je Provider-Request. `get_ai_usage_stats()`:
Gesamt-/Modellstatistik.
`inputTokens = uncachedInputTokens + cachedInputTokens + cacheWriteTokens`.
`cacheWrite30mTokens`/`cacheWrite12hTokens`: gemeldete TTL-Teilmengen.
`cacheHitRate` = gebuchte Reads / Input (0–1, ohne Input `null`).
Write-Tarife statt regulärem Input: 1,25× (30m/fehlende TTL), 2,5× (12h).
`knownCostUsd`: bepreister Teilbetrag. `totalCostUsd`: `null` bei fehlenden
Angaben. Konservative Modellpreise: Schätzung, keine Abrechnung.

Response-Verkettung und Prompt-Caching sind getrennte Mechanismen. Ein
Context- oder Checkpoint-Zeiger garantiert keinen Cache-Hit und verlängert
keine Cache-Laufzeit. Auch bei `previous_response_id` bleibt die Vorgeschichte
Modellkontext und kann als Input abgerechnet werden. Ein Cache spart
Provider-Verarbeitung und gegebenenfalls Kosten, nicht Kontextfensterplatz.
Bei Modellwechseln darf kein modellübergreifender Cache-Hit vorausgesetzt
werden. Cache-Warming ist bewusst nicht implementiert.

Die Verfügbarkeit gespeicherter Provider-Antworten und die Lebensdauer des
Prompt-Caches sind ebenfalls verschieden. Abgelaufene oder nicht zugreifbare
Response-IDs werden als Provider-Fehler sichtbar; der Harness startet nicht
heimlich eine inhaltsleere neue Unterhaltung. Er führt hier keine automatische
Kontextzusammenfassung oder dauerhafte lokale Gesprächsspeicherung ein.

Provider-Referenzen:
[Conversation state](https://developers.openai.com/api/docs/guides/conversation-state),
[Prompt caching](https://developers.openai.com/api/docs/guides/prompt-caching).

## Best-Practice-Abgleich und Grenzen

Stand: 29. November 2026. Der Abgleich umfasst die oben verlinkte aktuelle
OpenAI-Dokumentation, den Quellcode von **Pi Coding Agent** und technische
Erfahrungsberichte größerer Plattformbetreiber. Die folgenden Schlussfolgerungen
beziehen sich auf diese konkrete Integration; Kennzahlen anderer Produkte sind
keine gemessenen Einsparungen des Harness.

| Quelle | Beobachtung | Konsequenz für den Harness |
| --- | --- | --- |
| [Pi: Skill-Katalog](https://github.com/earendil-works/pi/blob/ec4f8c0e338a2ce4f7341169f22c4e071139513e/packages/coding-agent/src/core/skills.ts) | Metadaten beschreiben verfügbare Skills; Inhalte werden über ein Lesetool nachgeladen. | Den kompakten Katalog und das bedarfsgesteuerte Laden beibehalten. |
| [Pi: OpenAI-Adapter](https://github.com/earendil-works/pi/blob/ec4f8c0e338a2ce4f7341169f22c4e071139513e/packages/ai/src/api/openai-responses-shared.ts) | Die interne System-Rolle wird für unterstützte Reasoning-Modelle auf `developer` abgebildet; beim Replay bleiben Assistant-Phasen erhalten. | Interne Namen und tatsächliche API-Rollen unterscheiden; Phasen nicht in den Ergebnistext mischen oder aus der History entfernen. |
| [Pi: Ausgabelimits](https://github.com/earendil-works/pi/blob/ec4f8c0e338a2ce4f7341169f22c4e071139513e/packages/coding-agent/src/core/tools/truncate.ts) | Leseresultate werden nach Zeilen und Bytes begrenzt. | Skill-Ressourcen in fortsetzbaren Byte-Bereichen bereitstellen. |
| [Cursor, 6. Januar 2026](https://cursor.com/blog/dynamic-context-discovery) | Skill- und Tooldetails werden dynamisch geladen; lange Resultate bleiben als Dateien abrufbar. | Relevantes Material gezielt laden und eine Fortsetzung ermöglichen. |
| [Vercel, 22. Dezember 2025](https://vercel.com/blog/we-removed-80-percent-of-our-agents-tools) | Eine vereinfachte Toolarchitektur verbesserte den internen SQL-Agenten; der veröffentlichte Vergleich umfasst fünf Aufgaben. | Beschreibungen und Tools vereinfachen, wenn der konkrete Workflow das trägt; daraus folgt kein allgemeiner Vorteil unbeschränkter Shell-Zugriffe. |
| [Cloudflare, 20. Februar 2026](https://blog.cloudflare.com/code-mode-mcp/) | Zwei generische Tools erschließen eine große API, ohne alle Operationsschemata vorab einzubetten. Die Vergleichsgröße ist der Definitionsumfang. | Generische Skilltools beibehalten; daraus keine Aussage über Gesamttokens einer Aufgabe ableiten. |

Pi wurde am Commit `ec4f8c0e338a2ce4f7341169f22c4e071139513e` geprüft
(`badlogic/pi-mono` wird auf dieses Repository umgeleitet). Sein normaler
[Responses-Pfad](https://github.com/earendil-works/pi/blob/ec4f8c0e338a2ce4f7341169f22c4e071139513e/packages/ai/src/api/openai-responses.ts)
verwendet `store: false` mit History-Replay. Der Harness verwendet gespeicherte
Responses und `previous_response_id`; zusätzliches Replay würde seine History
duplizieren. Diese Architekturen sind daher nicht als identische Rezepte zu
übernehmen.

Die Korrekturen verhindern ein konkretes Vermischen von Commentary und
Endergebnis, beseitigen widersprüchliche String-Rückgabebeschreibungen und
begrenzen die erste Ausgabe großer Skill-Ressourcen. Muss die ganze Ressource
gelesen werden, entstehen weitere Toolrunden. Ein geringerer Gesamtverbrauch
oder bessere Modellantworten sind ohne vergleichbare Aufgabenläufe nicht als
Prozentwert belegt. Dafür die fachliche Ergebnisqualität, sämtliche Runden,
Input-/Output-Tokens, Cache-Reads und -Writes sowie Latenz gemeinsam auswerten.

Weitere Grenzen für eine spätere, gezielte Optimierung:

- Die neue Bereichs-API gilt für Skill-Referenzen und -Assets. Zeilenbasierte
  Filesystem-Reads und Grep-Treffer können bei sehr langen Zeilen weiterhin groß
  werden; ebenso Skriptausgaben und anwendungsspezifische Vollindizes. Eine
  pauschale Kürzung ohne abrufbare Fortsetzung würde benötigten Inhalt verlieren.
- `configuration_update` und `additional_tools` können bei unterstützten
  Modellen Konfigurationswechsel am Gesprächsende abbilden. Die generische
  Harness-API übersetzt ihre Optionen nicht automatisch dorthin. Dafür wären
  modellabhängige Fähigkeiten und persistierter Konfigurationsstand erforderlich.
- Der Harness unterstützt optionale native Context Compaction; standardmäßig
  ist sie deaktiviert. Eine zusätzliche selbst erzeugte Kurzfassung ersetzt
  nicht verlustfrei die Provider-History. Der Harness kürzt bestehende
  Nachrichten oder Toolergebnisse nicht nachträglich.

Diese Grenzen folgen aus dem Codevergleich und OpenAIs
[Hinweisen zum stabilen Präfix](https://developers.openai.com/api/docs/guides/keep-prefix-unchanged).

## Aufbau und Kompatibilität

`AiContext` verwaltet nur Kontextzustand, vorbereitete Prompts/Tools,
Konfiguration und die Ausführungskoordination. Die Operationen liegen in
separaten Dateien
unter `src/Context/Traits/`: `TextTrait`, `FileTrait`, `StructTrait`,
`StructArrayTrait` und `ImageTrait`. Die globalen Funktionen lösen lediglich
den Kontext auf und reichen ihre bisherigen Argumente weiter.

Die globale API erhält in diesem Schritt keinen Breaking Change. Änderungen
an ihrem Aufrufvertrag sind für einen späteren Schritt reserviert. Der
interne Modell-Callback `write_files` verwendet jetzt das strukturierte
`files`-/`edits`-Format statt paralleler `filenames`-/`contents`-Listen.
Anwendungen, die interne Tool-Payloads in eigenen Mocks fest verdrahten,
müssen diese Mocks entsprechend aktualisieren. Unlesbare Dateien werden aus
Sicherheitsgründen nicht mehr wie neue, leere Dateien behandelt.


## Context direkt an Domain-Objekte binden

`AiContextTrait` bindet genau einen `AiContext` an ein beliebiges
Domain-Objekt. Dadurch stehen dieselben High-Level-Operationen mit dem Prefix
`ai_` direkt am Objekt zur Verfügung:

```php
final readonly class Mail
{
    use AiContextTrait;

    public function __construct(AiContext $context)
    {
        $this->ai_set_context($context);
    }
}

$answer = $mail->ai_text('Was ist die aktuelle offene Frage?');
$ready = $mail->ai_yes_no('Kann diese Mail sicher beantwortet werden?');
$action = $mail->ai_choice('Welche Aktion passt?', ['reply', 'forward']);
```

Der Context wird genau einmal gebunden. Das verhindert, dass ein Domain-Objekt
nach ersten AI-Aufrufen unbemerkt auf einen anderen Conversation-Cursor
wechselt. Ohne explizite Bindung erstellt der erste `ai_*`-Aufruf lazy einen
leeren `AiContext`. Alternativ initialisiert `ai_prepare()` einen Context mit
Prepared Prompts, Tools und Defaults.

Das Trait delegiert `do`, `text`, `file`, `struct`, `structArray`,
`image`, `choice`, `choices`, `yesNo`, `rank` und `score`.
Zusätzlich stehen `ai_get_content_by_id()` für die exakte Content-Auflösung
und `ai_query_content()` für AI-gestützte Content-Selektion zur Verfügung.
`ai_query_content()` liefert ein `AiContentResultSet`, das erneut abgefragt
oder mit `withContext()` auf einen frischen beziehungsweise bestehenden
Conversation-Branch gesetzt werden kann.

Außerdem stehen `ai_set_checkpoint()`, `ai_rollback()`,
`ai_export_state()`, `ai_import_state()` und
`ai_get_response_id()` zur Verfügung. Der eigentliche Context ist über
`ai_get_context()` erreichbar.

Das Trait speichert nur die Referenz auf den Context. Daher kann es auch in
readonly Domain-Objekten verwendet werden: Die Property-Referenz bleibt
readonly, während der gebundene `AiContext` seinen internen Conversation-State
weiterentwickelt.

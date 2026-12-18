<?php
declare(strict_types=1);

/* ════════════════════════════════════════════════════════════════
 *  Fahrzeugverwaltung – universelle REST-API
 * ════════════════════════════════════════════════════════════════
 *  Jede Tabelle aus RESSOURCEN kann per HTTP gelesen, angelegt,
 *  geändert und gelöscht werden. Die Spalten liest die API selbst
 *  aus der Datenbank – eine neue Spalte braucht keine Codeänderung.
 *
 *  Aufrufe (Beispiel: XAMPP, Ordner htdocs/MyEndPoint):
 *
 *    GET    api.php                  Übersicht: alle Ressourcen mit ihren Feldern
 *                                     (Typ, Pflichtfeld, Primärschlüssel, Fremdschlüssel)
 *    GET    api.php/fahrzeuge        Liste
 *    GET    api.php/fahrzeuge/5      ein Datensatz
 *    POST   api.php/fahrzeuge        neu anlegen
 *    PUT    api.php/fahrzeuge/5      ändern (nur die mitgeschickten Felder, PATCH genauso)
 *    DELETE api.php/fahrzeuge/5      löschen
 *
 *  Listen:  ?spalte=wert          Filter, mehrere werden mit UND verknüpft
 *           ?name=VW*             * als Platzhalter
 *           ?sort=name,-leistung  sortieren, - = absteigend
 *           ?limit=20&offset=40   seitenweise abrufen
 *
 *  Daten senden als JSON (Content-Type: application/json)
 *  oder als Formular (application/x-www-form-urlencoded / multipart).
 *
 *  HTML-Formulare kennen nur GET und POST. Darum: method="post" und ein
 *  verstecktes Feld _method mit PUT, PATCH oder DELETE (alternativ der
 *  Header X-HTTP-Method-Override). Das alte Feld "operation" mit
 *  GET/POST/UPDATE/DELETE wird weiterhin verstanden. Steht keine ID in
 *  der URL, wird sie aus dem Feld gelesen, das wie der Primärschlüssel
 *  heißt. Felder, die mit _ beginnen, werden ignoriert.
 *
 *  Spaltennamen: Groß-/Kleinschreibung ist egal (fid = FID), wie in MySQL.
 *
 *  Verweise zwischen Tabellen erkennt die API an echten Fremdschlüsseln –
 *  oder an der Namensregel: Eine Spalte, die so heißt wie der Primärschlüssel
 *  einer anderen Tabelle, verweist auf diese (fahrzeuge.FTID → fahrzeugtypen.FTID).
 *  Beim Speichern wird geprüft, ob es den Eintrag gibt; beim Löschen, ob er
 *  noch verwendet wird.
 *
 *  Datentypen: Auch Typ und Grenzen jedes Felds kommen aus der Datenbank
 *  (src/Mapping/TypeCaster.php). Jede Eingabe wird VOR der Datenbank geprüft
 *  und umgewandelt, z. B. "4,2" → 4.2, "ja" → 1, "24.12.2026" → 2026-12-24.
 *  Passt ein Wert nicht, kommt 400 mit dem Feldnamen.
 *
 *  Konfiguration: config/gateway.php (Ressourcen, Verbindung, Grenzen, CORS),
 *  Zugangsdaten in config/.env (Vorlage: config/.env.example, nicht im Git).
 *  Eine Anmeldung gibt es in Version 1 nicht – Zugriffskontrolle kommt optional
 *  mit dem SecurityCore (siehe README).
 *
 *  Antwort immer JSON. Bei Fehlern: {"fehler": "...", "details": [...]}
 *  Voraussetzung: PHP 8.1 oder neuer (8.2 empfohlen).
 * ════════════════════════════════════════════════════════════════ */


/* ── 1) KONFIGURATION ─────────────────────────────────────────────
 *  Die Werte kommen aus config/gateway.php (geladen in Abschnitt 6a)
 *  und stehen danach als Konstanten bereit:
 *    API_DEBUG       genaue Fehlermeldungen in der Antwort (Standard: aus)
 *    RESSOURCEN      Name in der URL → Tabelle in der Datenbank (Whitelist)
 *    DB_NAME         Name der Verbindung aus "verbindungen", die alle Ressourcen nutzen
 *    LIMIT_STANDARD  so viele Datensätze liefert eine Liste ohne ?limit=
 *    LIMIT_MAXIMUM   mehr gibt es auch mit ?limit= nicht
 *    CORS_URSPRUENGE Webseiten, die die API per JavaScript aufrufen dürfen
 */

// Klassen aus src/ laden (PSR-4: Gateway\Mapping\TypeCaster → src/Mapping/TypeCaster.php).
// Mit Composer übernimmt vendor/autoload.php das, ohne Composer der kleine Lader hier.
if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
} else {
    spl_autoload_register(function (string $klasse): void {
        if (str_starts_with($klasse, 'Gateway\\')) {
            $datei = __DIR__ . '/src/' . str_replace('\\', '/', substr($klasse, strlen('Gateway\\'))) . '.php';
            if (is_file($datei)) {
                require $datei;
            }
        }
    });
}

use Gateway\Config\ConfigLoader;
use Gateway\Config\ConfigValidator;
use Gateway\Connection\ConnectionManager;
use Gateway\Connector\PdoConnector;
use Gateway\Http\ErrorHandler;
use Gateway\Http\HttpFehler;
use Gateway\Http\Request;
use Gateway\Http\Response;
use Gateway\Http\Router;
use Gateway\Mapping\TypeCaster;

// MySQL-Fehler, die der Client verursacht hat → passender Statuscode statt 500.
// Schlüssel = MySQL-Fehlernummer
const MYSQL_FEHLER = [
    1048 => [400, 'Ein Pflichtfeld ist leer.'],
    1062 => [409, 'Ein Datensatz mit diesem Wert existiert bereits.'],
    1264 => [400, 'Eine Zahl liegt außerhalb des erlaubten Bereichs.'],
    1265 => [400, 'Ein Wert passt nicht zum Spaltentyp.'],
    1292 => [400, 'Ein Datum oder eine Uhrzeit ist ungültig.'],
    1366 => [400, 'Ein Wert passt nicht zum Spaltentyp.'],
    1406 => [400, 'Ein Text ist zu lang.'],
    1451 => [409, 'Der Datensatz wird noch von einer anderen Tabelle verwendet.'],
    1452 => [400, 'Ein Verweis zeigt auf einen Datensatz, den es nicht gibt.'],
];


/* ── 2) ANTWORTEN UND FEHLER ──────────────────────────────────────
 *  Seit Schritt 3 (KLASSENPLAN.md, Abschnitt 19) übernehmen das Klassen aus src/Http:
 *    throw new HttpFehler(404, '…')   statt fehler(404, '…')
 *    Response::json(200, $daten)      statt antwort(200, $daten)
 *    ErrorHandler                     statt exceptionBehandeln()
 *  Ausgegeben wird nur noch einmal, ganz am Ende von Abschnitt 6.
 */

// MySQL-Fehler, die der Client verursacht hat (Tabelle MYSQL_FEHLER), als HttpFehler mit
// passendem Status. Die PDOException hängt als Ursache dran, ihre Meldung zeigt der
// ErrorHandler nur bei debug. Zieht in Schritt 4 in den PdoDriver um.
function datenbankFehler(Throwable $e): Throwable
{
    $nummer = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
    if (!isset(MYSQL_FEHLER[$nummer])) {
        return $e;
    }
    [$status, $meldung] = MYSQL_FEHLER[$nummer];
    return new HttpFehler($status, $meldung, [], [], $e);
}


/* ── 3) DATENBANK ─────────────────────────────────────────────── */

// Der ConnectionManager des Requests. Einmal in Abschnitt 6a gesetzt, danach nur gelesen.
// Fällt mit Schritt 8 weg: Dann baut der Kernel ihn und gibt ihn per Konstruktor weiter.
function verbindungen(?ConnectionManager $neu = null): ConnectionManager
{
    static $manager = null;
    if ($neu !== null) {
        $manager = $neu;
    }
    return $manager ?? throw new LogicException('ConnectionManager ist noch nicht gesetzt.');
}

// PDO-Verbindung der Ressourcen. Aufgebaut wird sie beim ersten Aufruf, danach wiederverwendet.
// Ist die Datenbank nicht erreichbar → VerbindungFehlgeschlagen → 503
function db(): PDO
{
    $pdo = verbindungen()->get(DB_NAME);
    if (!$pdo instanceof PDO) {
        throw new LogicException('Verbindung "' . DB_NAME . '" ist keine PDO-Verbindung.');
    }
    return $pdo;
}

// Tabellen- und Spaltennamen lassen sich nicht als ?-Parameter binden.
// Darum kommen sie nur aus RESSOURCEN oder spalten() – nie direkt vom Client –
// und werden zusätzlich in Backticks gesetzt: name → `name`
function bezeichner(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

// Liest die Spalten einer Tabelle aus der Datenbank (pro Aufruf nur einmal).
// Ergebnis z. B. ['FTID' => ['typ' => 'int(11)', 'datentyp' => 'int', 'min' => -2147483648,
//                            'max' => 2147483647, 'pk' => false, 'auto' => false,
//                            'null' => false, 'pflicht' => true,
//                            'verweis' => ['ressource' => 'fahrzeugtypen', 'spalte' => 'FTID']], ...]
function spalten(string $tabelle): array
{
    static $cache = [];
    if (isset($cache[$tabelle])) return $cache[$tabelle];

    $spalten = [];
    foreach (db()->query('SHOW COLUMNS FROM ' . bezeichner($tabelle)) as $s) {
        $auto = str_contains($s['Extra'], 'auto_increment');
        $spalten[$s['Field']] = [
            'typ'     => $s['Type'],            // so, wie die Datenbank ihn meldet, z. B. int(11)
        ] + TypeCaster::fromSql($s['Type']) + [ // einheitlich: datentyp, min, max, laenge, werte …
            'pk'      => $s['Key'] === 'PRI',   // Primärschlüssel
            'auto'    => $auto,                 // AUTO_INCREMENT: vergibt MySQL selbst
            'null'    => $s['Null'] === 'YES',  // darf leer (NULL) sein
            // Pflicht = darf nicht NULL sein, hat keinen Standardwert und wird nicht automatisch vergeben
            'pflicht' => $s['Null'] === 'NO' && $s['Default'] === null && !$auto,
            'verweis' => null,                  // Fremdschlüssel → siehe unten
        ];
    }

    // Fremdschlüssel: Welche Spalte verweist auf welche Tabelle? Ein Client kann daraus
    // z. B. eine Auswahlliste bauen (typId → alle Einträge aus fahrzeugtypen).
    // Nur Verweise auf Tabellen aus RESSOURCEN werden gemeldet.
    $verweise = db()->prepare(
        'SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
           FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL'
    );
    $verweise->execute([$tabelle]);
    $tabellenKlein = array_map('strtolower', RESSOURCEN);   // Windows speichert Tabellennamen klein

    foreach ($verweise as $v) {
        $ressource = array_search(strtolower($v['REFERENCED_TABLE_NAME']), $tabellenKlein, true);
        if ($ressource !== false && isset($spalten[$v['COLUMN_NAME']])) {
            $spalten[$v['COLUMN_NAME']]['verweis'] = [
                'ressource' => $ressource,
                'spalte'    => $v['REFERENCED_COLUMN_NAME'],
            ];
        }
    }

    // Ohne echten Fremdschlüssel gilt die Namensregel: Eine Spalte, die so heißt wie der
    // Primärschlüssel einer anderen Tabelle, verweist auf diese. Beispiel: fahrzeuge.FTID → fahrzeugtypen
    foreach ($spalten as $name => $s) {
        $ziel = primaerschluesselNamen()[strtolower((string) $name)] ?? null;
        if ($ziel !== null && !$s['pk'] && $s['verweis'] === null) {
            $spalten[$name]['verweis'] = $ziel;
        }
    }
    return $cache[$tabelle] = $spalten;
}

// Primärschlüssel aller Tabellen aus RESSOURCEN, für die Namensregel oben.
// Ergebnis z. B. ['ftid' => ['ressource' => 'fahrzeugtypen', 'spalte' => 'FTID'], ...]
function primaerschluesselNamen(): array
{
    static $namen = null;
    if ($namen !== null) return $namen;

    $proTabelle = [];
    $abfrage = db()->query(
        "SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY'"
    );
    foreach ($abfrage as $z) {
        $proTabelle[strtolower($z['TABLE_NAME'])][] = $z['COLUMN_NAME'];
    }

    $namen   = [];
    $doppelt = [];
    foreach (RESSOURCEN as $ressource => $tabelle) {
        $pk = $proTabelle[strtolower($tabelle)] ?? [];
        if (count($pk) !== 1) continue;
        $schluessel = strtolower($pk[0]);
        if (isset($namen[$schluessel])) $doppelt[] = $schluessel;
        $namen[$schluessel] = ['ressource' => $ressource, 'spalte' => $pk[0]];
    }
    foreach ($doppelt as $schluessel) {
        unset($namen[$schluessel]);   // heißen zwei Schlüssel gleich (z. B. "id"), ist die Regel nicht eindeutig
    }
    return $namen;
}

// Echter Spaltenname, Groß-/Kleinschreibung egal: "fid" → "FID". null = gibt es nicht.
function spalteFinden(string $tabelle, string $name): ?string
{
    foreach (array_keys(spalten($tabelle)) as $spalte) {
        if (strcasecmp((string) $spalte, $name) === 0) return (string) $spalte;
    }
    return null;
}

// Feldnamen der Eingabe auf die echten Spaltennamen bringen: {"fahrzeug_name": …} → {"Fahrzeug_Name": …}
// Unbekannte Namen bleiben, wie sie sind – die meldet später felderPruefen().
function namenAngleichen(string $tabelle, array $daten): array
{
    $ergebnis = [];
    foreach ($daten as $name => $wert) {
        $ergebnis[spalteFinden($tabelle, (string) $name) ?? $name] = $wert;
    }
    return $ergebnis;
}

// Name der Primärschlüssel-Spalte. Zugriffe per ID brauchen genau eine.
function primaerschluessel(string $tabelle): string
{
    $pk = array_keys(array_filter(spalten($tabelle), fn(array $s) => $s['pk']));
    if (count($pk) !== 1) {
        throw new HttpFehler(500, "Tabelle \"$tabelle\" braucht genau einen Primärschlüssel für Zugriffe per ID.");
    }
    return (string) $pk[0];
}


/* ── 4) EINGABEN LESEN UND PRÜFEN ─────────────────────────────── */

// Liest die gesendeten Daten – egal ob JSON oder Formular, egal mit welcher Methode.
// Den rohen Body liefert der Request (bei multipart schon als a=1&b=2 nachgebaut).
// Wird in Schritt 7 durch die Codecs ersetzt.
function eingabeLesen(Request $request): array
{
    $roh = $request->body;
    $typ = $request->contentType();

    // JSON: am Content-Type zu erkennen – oder daran, dass der Text mit { beginnt
    if (str_contains($typ, 'json') || str_starts_with(ltrim($roh), '{')) {
        if (trim($roh) === '') {
            return [];
        }
        $daten = json_decode($roh, true);
        if (!is_array($daten) || ($daten !== [] && array_is_list($daten))) {
            throw new HttpFehler(400, 'Ungültiges JSON. Erwartet wird ein Objekt, z. B. {"name": "Golf"}.');
        }
        return $daten;
    }

    // Formular (urlencoded oder multipart): Felder zerlegen
    parse_str($roh, $daten);
    return $daten;
}

// Entfernt Steuerfelder (_method, operation und alles, was mit _ beginnt)
function ohneSteuerfelder(array $daten): array
{
    return array_filter(
        $daten,
        fn($schluessel) => !str_starts_with((string) $schluessel, '_') && $schluessel !== 'operation',
        ARRAY_FILTER_USE_KEY
    );
}

// Prüft die gesendeten Felder gegen die Spalten der Tabelle.
// $neu = true beim Anlegen (Pflichtfelder müssen da sein), false beim Ändern.
// Gibt nur Felder zurück, die in die Tabelle geschrieben werden dürfen.
function felderPruefen(string $tabelle, array $daten, bool $neu): array
{
    $spalten   = spalten($tabelle);
    $felder    = [];
    $fehler    = [];
    $unbekannt = false;
    $gemeldet  = [];   // Felder mit eigener Fehlermeldung – nicht zusätzlich als "fehlt" melden

    foreach ($daten as $name => $wert) {
        $name = (string) $name;
        if (!isset($spalten[$name])) {
            $fehler[]  = "Unbekanntes Feld \"$name\".";
            $unbekannt = true;
            continue;
        }
        if (!$neu && $spalten[$name]['pk']) {
            $fehler[] = "Der Primärschlüssel \"$name\" kann nicht geändert werden.";
            continue;
        }
        if (is_array($wert)) {
            $fehler[] = "Feld \"$name\" muss ein einzelner Wert sein, keine Liste.";
            $gemeldet[$name] = true;
            continue;
        }
        if (is_string($wert)) $wert = trim($wert);                  // Texte werden getrimmt
        if ($wert === '' && $spalten[$name]['null']) $wert = null;  // leeres Formularfeld → NULL

        // Typ prüfen und umwandeln, z. B. "4,2" → 4.2, "ja" → 1, "24.12.2026" → "2026-12-24".
        // Ein leeres Pflichtfeld meldet weiter unten die Pflichtfeld-Prüfung.
        if ($wert !== null && !($wert === '' && $spalten[$name]['pflicht'])) {
            try {
                $wert = TypeCaster::cast($wert, $spalten[$name]);
            } catch (InvalidArgumentException $e) {
                $fehler[] = "Feld \"$name\": " . $e->getMessage() . '.';
                $gemeldet[$name] = true;
                continue;
            }
        }
        $felder[$name] = $wert;
    }

    // Pflichtfelder: beim Anlegen müssen sie da sein, beim Ändern dürfen sie nicht geleert werden
    foreach ($spalten as $name => $s) {
        if (!$s['pflicht'] || isset($gemeldet[$name])) continue;
        $vorhanden = array_key_exists($name, $felder);
        $leer      = $vorhanden && ($felder[$name] === null || $felder[$name] === '');
        if (($neu && !$vorhanden) || $leer) {
            $fehler[] = "Pflichtfeld \"$name\" fehlt.";
        }
    }

    // Verweise prüfen: Gibt es den Eintrag in der anderen Tabelle? (z. B. FTID 3 in fahrzeugtypen)
    // Echte Fremdschlüssel würden das auch tun – ohne sie macht es sonst niemand.
    foreach ($felder as $name => $wert) {
        $verweis = $spalten[$name]['verweis'];
        if ($verweis === null || $wert === null || $wert === '') continue;

        $abfrage = db()->prepare('SELECT COUNT(*) FROM ' . bezeichner(RESSOURCEN[$verweis['ressource']])
                                 . ' WHERE ' . bezeichner($verweis['spalte']) . ' = ?');
        $abfrage->execute([$wert]);
        if ((int) $abfrage->fetchColumn() === 0) {
            $fehler[] = "Feld \"$name\": Eintrag \"$wert\" gibt es in \"{$verweis['ressource']}\" nicht.";
        }
    }

    if ($unbekannt) {
        $fehler[] = 'Erlaubte Felder: ' . implode(', ', array_keys($spalten));
    }
    if ($fehler !== []) {
        throw new HttpFehler(400, 'Ungültige Eingaben.', $fehler);
    }
    return $felder;
}


/* ── 5) DIE VIER OPERATIONEN (CRUD) ───────────────────────────── */

// Einen Datensatz über seinen Primärschlüssel holen – oder 404
function holen(string $tabelle, string $id): array
{
    $pk = primaerschluessel($tabelle);

    // ID passend zum Typ des Primärschlüssels prüfen – MySQL würde "5abc" sonst als 5 lesen
    try {
        $schluesselwert = TypeCaster::cast($id, spalten($tabelle)[$pk]);
    } catch (InvalidArgumentException) {
        throw new HttpFehler(404, "Datensatz \"$id\" nicht gefunden.");
    }

    $abfrage = db()->prepare('SELECT * FROM ' . bezeichner($tabelle) . ' WHERE ' . bezeichner($pk) . ' = ?');
    $abfrage->execute([$schluesselwert]);
    $zeile = $abfrage->fetch();

    if ($zeile === false) {
        throw new HttpFehler(404, "Datensatz \"$id\" nicht gefunden.");
    }
    return $zeile;
}

// Liste mit Filter, Sortierung und Seiten (limit/offset)
function liste(string $tabelle, array $parameter): array
{
    $spalten = spalten($tabelle);
    $fehler  = [];

    // Steuerparameter herausnehmen – alles andere sind Filter
    $limit  = filter_var($parameter['limit'] ?? LIMIT_STANDARD, FILTER_VALIDATE_INT,
                         ['options' => ['min_range' => 1, 'max_range' => LIMIT_MAXIMUM]]);
    $offset = filter_var($parameter['offset'] ?? 0, FILTER_VALIDATE_INT,
                         ['options' => ['min_range' => 0]]);
    $sort   = $parameter['sort'] ?? '';
    unset($parameter['limit'], $parameter['offset'], $parameter['sort']);

    if ($limit === false)   $fehler[] = 'limit muss eine ganze Zahl von 1 bis ' . LIMIT_MAXIMUM . ' sein.';
    if ($offset === false)  $fehler[] = 'offset muss eine ganze Zahl ab 0 sein.';
    if (!is_string($sort))  $fehler[] = 'sort muss ein Text sein, z. B. sort=name,-leistung';

    // WHERE:  ?leistung=150&name=VW*  →  `leistung` = ? AND `name` LIKE ?
    $bedingungen = [];
    $werte       = [];
    foreach ($parameter as $spalte => $wert) {
        $spalte = (string) $spalte;
        if (!isset($spalten[$spalte])) {
            $fehler[] = "Unbekannter Filter \"$spalte\". Erlaubt: " . implode(', ', array_keys($spalten));
            continue;
        }
        if (!is_scalar($wert) && $wert !== null) {
            $fehler[] = "Filter \"$spalte\" muss ein einzelner Wert sein.";
            continue;
        }
        $wert = is_bool($wert) ? (string) (int) $wert : trim((string) $wert);
        if ($wert === '') continue;   // leeres Formularfeld = kein Filter

        if (str_contains($wert, '*')) {
            // * ist der Platzhalter. % und _ sind bei LIKE Sonderzeichen → maskieren
            $bedingungen[] = bezeichner($spalte) . ' LIKE ?';
            $werte[]       = str_replace(['\\', '%', '_', '*'], ['\\\\', '\\%', '\\_', '%'], $wert);
        } else {
            // Ohne Platzhalter: Wert passend zum Typ umwandeln – "?Leistung=abc" ist ein Fehler,
            // kein stiller Vergleich mit 0
            try {
                $werte[] = TypeCaster::cast($wert, $spalten[$spalte]);
            } catch (InvalidArgumentException $e) {
                $fehler[] = "Filter \"$spalte\": " . $e->getMessage() . '.';
                continue;
            }
            $bedingungen[] = bezeichner($spalte) . ' = ?';
        }
    }

    // ORDER BY:  ?sort=typ,-leistung  →  `typ` ASC, `leistung` DESC
    $sortierung = [];
    foreach (explode(',', is_string($sort) ? $sort : '') as $teil) {
        $teil = trim($teil);
        $name = ltrim($teil, '-');
        if ($name === '') continue;
        $spalte = spalteFinden($tabelle, $name);
        if ($spalte === null) {
            $fehler[] = "Unbekannte Sortierspalte \"$name\".";
            continue;
        }
        $sortierung[] = bezeichner($spalte) . (str_starts_with($teil, '-') ? ' DESC' : ' ASC');
    }
    // Ohne Angabe nach Primärschlüssel sortieren, damit die Seiten (limit/offset) stabil bleiben
    if ($sortierung === []) {
        foreach ($spalten as $name => $s) {
            if ($s['pk']) $sortierung[] = bezeichner((string) $name) . ' ASC';
        }
    }

    if ($fehler !== []) {
        throw new HttpFehler(400, 'Ungültige Parameter.', $fehler);
    }

    $von   = ' FROM ' . bezeichner($tabelle) . ($bedingungen ? ' WHERE ' . implode(' AND ', $bedingungen) : '');
    $order = $sortierung ? ' ORDER BY ' . implode(', ', $sortierung) : '';

    $anzahl = db()->prepare('SELECT COUNT(*)' . $von);
    $anzahl->execute($werte);

    // limit und offset sind oben als ganze Zahlen geprüft → dürfen direkt ins SQL
    $abfrage = db()->prepare('SELECT *' . $von . $order . " LIMIT $limit OFFSET $offset");
    $abfrage->execute($werte);

    return [
        'daten'  => $abfrage->fetchAll(),
        'gesamt' => (int) $anzahl->fetchColumn(),   // Treffer insgesamt, ohne limit
        'limit'  => $limit,
        'offset' => $offset,
    ];
}

// Neuen Datensatz anlegen und ihn so zurückgeben, wie er jetzt in der Datenbank steht
function anlegen(string $tabelle, array $daten): array
{
    $pk     = primaerschluessel($tabelle);
    $felder = felderPruefen($tabelle, $daten, true);

    $spaltenListe = implode(', ', array_map(fn($s) => bezeichner((string) $s), array_keys($felder)));
    $platzhalter  = implode(', ', array_fill(0, count($felder), '?'));

    db()->prepare('INSERT INTO ' . bezeichner($tabelle) . " ($spaltenListe) VALUES ($platzhalter)")
        ->execute(array_values($felder));

    // ID: selbst mitgeschickt – oder von MySQL vergeben (AUTO_INCREMENT)
    $neueId = isset($felder[$pk]) ? (string) $felder[$pk] : (string) db()->lastInsertId();
    return holen($tabelle, $neueId);
}

// Nur die mitgeschickten Felder ändern und den neuen Stand zurückgeben
function aendern(string $tabelle, string $id, array $daten): array
{
    $pk = primaerschluessel($tabelle);
    holen($tabelle, $id);   // 404, falls es den Datensatz nicht gibt

    // Viele Clients schicken das ganze Objekt zurück – samt ID. Passt sie, ist das in Ordnung.
    if (array_key_exists($pk, $daten) && (string) $daten[$pk] === $id) {
        unset($daten[$pk]);
    }

    $felder = felderPruefen($tabelle, $daten, false);
    if ($felder === []) {
        throw new HttpFehler(400, 'Keine Felder zum Ändern übergeben.');
    }

    $setzen = implode(', ', array_map(fn($s) => bezeichner((string) $s) . ' = ?', array_keys($felder)));
    db()->prepare('UPDATE ' . bezeichner($tabelle) . " SET $setzen WHERE " . bezeichner($pk) . ' = ?')
        ->execute([...array_values($felder), $id]);

    return holen($tabelle, $id);
}

// Löschen und den gelöschten Datensatz zurückgeben
function loeschen(string $tabelle, string $id): array
{
    $pk    = primaerschluessel($tabelle);
    $zeile = holen($tabelle, $id);   // 404, falls es den Datensatz nicht gibt
    verwendungPruefen($tabelle, $zeile);

    db()->prepare('DELETE FROM ' . bezeichner($tabelle) . ' WHERE ' . bezeichner($pk) . ' = ?')
        ->execute([$id]);

    return $zeile;
}

// Wird der Datensatz noch verwendet? Z. B. ein Fahrzeugtyp, den noch Fahrzeuge haben → 409
function verwendungPruefen(string $tabelle, array $zeile): void
{
    $ressource = array_search($tabelle, RESSOURCEN, true);

    foreach (RESSOURCEN as $andere => $andereTabelle) {
        foreach (spalten($andereTabelle) as $spalte => $s) {
            if (($s['verweis']['ressource'] ?? null) !== $ressource) continue;

            $abfrage = db()->prepare('SELECT COUNT(*) FROM ' . bezeichner($andereTabelle)
                                     . ' WHERE ' . bezeichner((string) $spalte) . ' = ?');
            $abfrage->execute([$zeile[$s['verweis']['spalte']]]);
            $anzahl = (int) $abfrage->fetchColumn();
            if ($anzahl > 0) {
                throw new HttpFehler(409, "Der Datensatz wird noch in \"$andere\" verwendet (Spalte $spalte, Anzahl: $anzahl).");
            }
        }
    }
}


/* ── 6) ABLAUF ────────────────────────────────────────────────── */

// 6a) Fehler abfangen. Bis die Config gelesen ist, gilt debug = aus.
//     Jede Ausnahme wird im ErrorHandler zur Response {fehler, details}, auch
//     Warnungen (→ ErrorException) und alles außerhalb des try unten.
$fehlerbehandlung = new ErrorHandler(false);
$fehlerbehandlung->registrieren();

$corsHeader = ['Vary' => 'Origin'];   // Antwort hängt vom Origin ab → Caches dürfen sie nicht vermischen

try {
    // Konfiguration laden (config/.env + config/gateway.php) und prüfen.
    // Ist sie fehlerhaft, startet die API nicht: 500, der Grund steht im Log.
    try {
        $config = ConfigLoader::load(__DIR__ . '/config');
    } catch (Throwable $e) {
        $meldung = $e instanceof RuntimeException
            ? $e->getMessage()                                  // z. B. "config/.env fehlt …"
            : 'config/gateway.php enthält einen Fehler: ' . $e->getMessage() . ' (Zeile ' . $e->getLine() . ')';
        error_log('Konfiguration: ' . $meldung);
        throw new HttpFehler(500, 'Konfiguration fehlerhaft. Details im Server-Log.');
    }

    $konfigFehler = ConfigValidator::validate($config);
    define('API_DEBUG', ($config['debug'] ?? false) === true);
    $fehlerbehandlung = new ErrorHandler(API_DEBUG);   // ab jetzt mit dem echten debug-Wert
    $fehlerbehandlung->registrieren();
    if ($konfigFehler !== []) {
        error_log('Konfiguration: ' . implode(' | ', $konfigFehler));
        throw new HttpFehler(500, 'Konfiguration fehlerhaft. Details im Server-Log'
            . (API_DEBUG ? '.' : ' oder mit API_DEBUG=1 in der Antwort.'), $konfigFehler);
    }

    // Werte aus der Konfiguration für den Rest der Datei bereitstellen (siehe Abschnitt 1)
    // Verbindungen baut der ConnectionManager erst, wenn eine Abfrage sie braucht.
    // Der PluginFinder kommt mit Schritt 6, bis dahin ist PdoConnector fest eingetragen.
    verbindungen(new ConnectionManager($config['verbindungen'], null, ['pdo' => PdoConnector::class]));
    define('DB_NAME', reset($config['ressourcen'])['verbindung']);
    define('RESSOURCEN', array_map(fn(array $r) => $r['quelle'], $config['ressourcen']));
    define('LIMIT_STANDARD', $config['grenzen']['limitStandard']);
    define('LIMIT_MAXIMUM', $config['grenzen']['limitMaximum']);
    define('CORS_URSPRUENGE', array_values($config['cors']['erlaubteUrspruenge'] ?? []));
    $maxAnfrageBytes = (int) ($config['grenzen']['maxAnfrageBytes'] ?? 5 * 1024 * 1024);
    unset($config);

    // Alles, was vom Client kommt. Body größer als maxAnfrageBytes → 413
    $request = Request::fromGlobals($maxAnfrageBytes);

    // CORS: Nur Webseiten aus cors.erlaubteUrspruenge dürfen die API per JavaScript von einer
    // ANDEREN Adresse aus aufrufen. "*" wäre ohne Anmeldung riskant: Jede Webseite, die jemand
    // im internen Netz öffnet, könnte sonst per JavaScript Daten lesen und ändern.
    $ursprung = $request->header('origin');
    if (in_array($ursprung, CORS_URSPRUENGE, true)) {
        $corsHeader += [
            'Access-Control-Allow-Origin'   => $ursprung,
            'Access-Control-Allow-Methods'  => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers'  => 'Content-Type, X-HTTP-Method-Override',
            'Access-Control-Expose-Headers' => 'Location',
        ];
    }

    // 6b) Route aus der URL lesen (Router, Route)
    //     /MyEndPoint/api.php/fahrzeuge/5  → ressource "fahrzeuge", id "5"
    //     /MyEndPoint/api/fahrzeuge/5      → dasselbe (mit der .htaccess)
    //     /MyEndPoint/fahrzeuge/5          → dasselbe (mit der .htaccess)
    //     Unbekannte Ressource oder mehr als zwei Teile → 404
    $route  = (new Router(array_keys(RESSOURCEN)))->route($request);
    $apiUrl = $request->basisUrl();

    if ($route->art !== 'uebersicht' && $route->art !== 'ressource') {
        // _login, _hilfe, _openapi und _convert kommen mit späteren Schritten (P2 Schritt 8, P3, P4)
        throw new HttpFehler(404, "\"$route->art\" gibt es in dieser Version noch nicht.");
    }
    $ressource = $route->ressource ?? '';
    $id        = $route->id;

    // 6c) Methode bestimmen
    if ($request->methode === 'OPTIONS') {
        $antwort = Response::leer(204);   // CORS-Vorabanfrage des Browsers
    } else {
        $daten   = eingabeLesen($request);
        // Formulare können nur GET/POST → gewünschte Methode aus _method, operation oder Header
        $request = $request->mitMethode($request->methodeBestimmen($daten));
        $methode = $request->methode;
        $daten   = ohneSteuerfelder($daten);

        $antwort = ausfuehren($methode, $ressource, $id, $daten, $request->parameter, $apiUrl);
    }
} catch (Throwable $e) {
    $antwort = $fehlerbehandlung->handle(datenbankFehler($e));
}

// 6f) Antwort ausgeben – die einzige Ausgabe der ganzen Datei
foreach ($corsHeader as $name => $wert) {
    $antwort->mitHeader($name, $wert);
}
$antwort->senden();


/* ── 7) OPERATION AUSFÜHREN ───────────────────────────────────────
 *  6d und 6e als Funktion, damit sie eine Response zurückgeben kann.
 *  Zieht in Schritt 8 in den OverviewController und den ResourceController um.
 */
function ausfuehren(string $methode, string $ressource, ?string $id, array $daten,
                    array $parameter, string $apiUrl): Response
{
    // 6d) Ohne Ressource: Übersicht – so kann jeder Client nachsehen, welche Ressourcen und
    //     Felder es gibt, mit Datentyp, Grenzen, Pflichtfeldern und Verweisen
    if ($ressource === '') {
        if ($methode !== 'GET') {
            throw new HttpFehler(405, 'Auf der Übersicht ist nur GET erlaubt.', [], ['Allow' => 'GET, OPTIONS']);
        }
        $uebersicht = [];
        foreach (RESSOURCEN as $name => $tabelle) {
            $uebersicht[$name] = ['url' => "$apiUrl/$name", 'felder' => spalten($tabelle)];
        }
        return Response::json(200, ['ressourcen' => $uebersicht]);
    }

    $tabelle = RESSOURCEN[$ressource];
    $daten   = namenAngleichen($tabelle, $daten);   // "fid" → "FID"

    // Formulare können die ID nicht in die URL schreiben → sie darf auch als Feld kommen,
    // das wie der Primärschlüssel heißt (z. B. <input type="hidden" name="id" value="5">)
    if ($id === null && in_array($methode, ['PUT', 'PATCH', 'DELETE'], true)) {
        $pk = primaerschluessel($tabelle);
        if (isset($daten[$pk]) && is_scalar($daten[$pk]) && trim((string) $daten[$pk]) !== '') {
            $id = trim((string) $daten[$pk]);
            unset($daten[$pk]);
        }
    }

    // 6e) Operation ausführen
    switch ($methode) {
        case 'GET':
            // Bei einer Liste zählen Query-Parameter (und Formularfelder) als Filter
            return Response::json(200, $id === null
                ? liste($tabelle, namenAngleichen($tabelle, array_merge($daten, ohneSteuerfelder($parameter))))
                : holen($tabelle, $id));

        case 'POST':
            if ($id !== null) {
                throw new HttpFehler(405, "Zum Anlegen POST an api.php/$ressource senden – ohne ID.",
                                     [], ['Allow' => 'GET, PUT, PATCH, DELETE']);
            }
            $ergebnis = anlegen($tabelle, $daten);
            return Response::json(201, $ergebnis)   // 201 = angelegt
                ->mitHeader('Location', "$apiUrl/$ressource/"
                    . rawurlencode((string) $ergebnis[primaerschluessel($tabelle)]));

        case 'PUT':
        case 'PATCH':
            if ($id === null) {
                throw new HttpFehler(400, "ID fehlt, z. B. PUT api.php/$ressource/5");
            }
            return Response::json(200, aendern($tabelle, $id, $daten));

        case 'DELETE':
            if ($id === null) {
                throw new HttpFehler(400, "ID fehlt, z. B. DELETE api.php/$ressource/5");
            }
            return Response::json(200, [
                'meldung'   => "Datensatz \"$id\" wurde gelöscht.",
                'geloescht' => loeschen($tabelle, $id),
            ]);

        default:
            throw new HttpFehler(405, "Methode $methode wird nicht unterstützt.",
                                 [], ['Allow' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS']);
    }
}

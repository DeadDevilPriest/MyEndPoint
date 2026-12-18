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
 *  Konfiguration: config/gateway.php (Ressourcen, Verbindungen, Grenzen, CORS),
 *  Zugangsdaten in config/.env (Vorlage: config/.env.example, nicht im Git).
 *  Eine Anmeldung gibt es in Version 1 nicht – Zugriffskontrolle kommt optional
 *  mit dem SecurityCore (siehe README).
 *
 *  Antwort immer JSON. Bei Fehlern: {"fehler": "...", "details": [...]}
 *  Voraussetzung: PHP 8.1 oder neuer (8.2 empfohlen).
 * ════════════════════════════════════════════════════════════════ */


/* ── 1) KLASSEN LADEN ─────────────────────────────────────────────
 *  Die Arbeit machen seit Phase 2 die Klassen in src/ (KLASSENPLAN.md, Abschnitt 19):
 *    Request, Router, Response, ErrorHandler, HttpFehler        Schritt 3  (src/Http)
 *    ConnectionManager, PdoConnector                            Schritt 1  (src/Connection, src/Connector)
 *    PluginFinder (findet die Connectoren selbst)               Schritt 6  (src/Plugin)
 *    DriverFactory, PdoDriver, SchemaCache, Query, QueryParser  Schritt 4  (src/Driver, src/Schema, src/Query)
 *    FieldMapper, ReferenceChecker                              Schritt 5  (src/Mapping)
 *    Codec, CodecRegistry, JsonCodec, FormCodec                 Schritt 7  (src/Codec)
 *  Was hier noch steht, zieht der Kernel (Schritt 8) zu sich (Controller).
 */

// PSR-4: Gateway\Mapping\TypeCaster → src/Mapping/TypeCaster.php.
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

use Gateway\Codec\Codec;
use Gateway\Codec\CodecRegistry;
use Gateway\Config\ConfigLoader;
use Gateway\Config\ConfigValidator;
use Gateway\Connection\ConnectionManager;
use Gateway\Connector\Connector;
use Gateway\Driver\DriverFactory;
use Gateway\Http\ErrorHandler;
use Gateway\Http\HttpFehler;
use Gateway\Http\Request;
use Gateway\Http\Response;
use Gateway\Http\Router;
use Gateway\Mapping\FieldMapper;
use Gateway\Mapping\ReferenceChecker;
use Gateway\Plugin\PluginFinder;
use Gateway\Query\QueryParser;
use Gateway\Schema\SchemaCache;


/* ── 2) OPERATION AUSFÜHREN ───────────────────────────────────────
 *  Übersicht und CRUD. Zieht in Schritt 8 in den OverviewController und den ResourceController um.
 */
function ausfuehren(string $methode, string $ressource, ?string $id, array $daten, array $parameter,
                    string $apiUrl, DriverFactory $treiber, QueryParser $parser, Codec $ausgabe): Response
{
    // Datensätze gehen im gewünschten Format hinaus (Codec), alles andere ist immer JSON
    $antwort = fn(int $status, string $body): Response
        => Response::roh($status, $body, $ausgabe->mimeTypes()[0] . '; charset=utf-8');

    // Ohne Ressource: Übersicht – so kann jeder Client nachsehen, welche Ressourcen und
    // Felder es gibt, mit Datentyp, Grenzen, Pflichtfeldern und Verweisen
    if ($ressource === '') {
        if ($methode !== 'GET') {
            throw new HttpFehler(405, 'Auf der Übersicht ist nur GET erlaubt.', [], ['Allow' => 'GET, OPTIONS']);
        }
        $uebersicht = [];
        foreach ($treiber->ressourcen() as $name) {
            $mapper = new FieldMapper($treiber->fuer($name)->schema());
            $uebersicht[$name] = ['url' => "$apiUrl/$name", 'felder' => $mapper->felder()];
        }
        return Response::json(200, ['ressourcen' => $uebersicht]);
    }

    $driver   = $treiber->fuer($ressource);
    $mapper   = new FieldMapper($driver->schema());
    $verweise = new ReferenceChecker($treiber);
    $nichtGefunden = fn(string $id): HttpFehler => new HttpFehler(404, "Datensatz \"$id\" nicht gefunden.");

    // Formulare können die ID nicht in die URL schreiben → sie darf auch als Feld kommen,
    // das wie der Primärschlüssel heißt (z. B. <input type="hidden" name="id" value="5">)
    if ($id === null && in_array($methode, ['PUT', 'PATCH', 'DELETE'], true)) {
        foreach ($daten as $name => $wert) {
            if ($mapper->pk() !== null && $mapper->spalte((string) $name) === $mapper->pk()
                && is_scalar($wert) && trim((string) $wert) !== '') {
                $id = trim((string) $wert);
                unset($daten[$name]);
                break;
            }
        }
    }

    switch ($methode) {
        case 'GET':
            if ($id !== null) {
                $zeile = $driver->get($id) ?? throw $nichtGefunden($id);
                return $antwort(200, $ausgabe->encodeEinzeln($mapper->ausgabe($zeile)));
            }
            // Bei einer Liste zählen Query-Parameter (und Formularfelder) als Filter
            $query    = $parser->parse(array_merge($daten, FieldMapper::ohneSteuerfelder($parameter)), $mapper);
            $ergebnis = $driver->find($query);
            return $antwort(200, $ausgabe->encodeListe(
                array_map(fn(array $z): array => $mapper->ausgabe($z), $ergebnis['daten']),
                $query->seite($ergebnis['gesamt']),
            ));

        case 'POST':
            if ($id !== null) {
                throw new HttpFehler(405, "Zum Anlegen POST an api.php/$ressource senden – ohne ID.",
                                     [], ['Allow' => 'GET, PUT, PATCH, DELETE']);
            }
            $zeile = $mapper->eingabe($daten, true);
            $verweise->beimSpeichern($ressource, $zeile);
            $neu   = $mapper->ausgabe($driver->create($zeile));
            return $antwort(201, $ausgabe->encodeEinzeln($neu))   // 201 = angelegt
                ->mitHeader('Location', "$apiUrl/$ressource/" . rawurlencode((string) ($neu[$mapper->pk()] ?? '')));

        case 'PUT':
        case 'PATCH':
            if ($id === null) {
                throw new HttpFehler(400, "ID fehlt, z. B. PUT api.php/$ressource/5");
            }
            $driver->get($id) ?? throw $nichtGefunden($id);
            // Viele Clients schicken das ganze Objekt zurück – samt ID. Passt sie, ist das in Ordnung.
            foreach ($daten as $name => $wert) {
                if ($mapper->spalte((string) $name) === $mapper->pk() && is_scalar($wert) && (string) $wert === $id) {
                    unset($daten[$name]);
                }
            }
            $zeile = $mapper->eingabe($daten, false);
            if ($zeile === []) {
                throw new HttpFehler(400, 'Keine Felder zum Ändern übergeben.');
            }
            $verweise->beimSpeichern($ressource, $zeile);
            return $antwort(200, $ausgabe->encodeEinzeln($mapper->ausgabe($driver->update($id, $zeile))));

        case 'DELETE':
            if ($id === null) {
                throw new HttpFehler(400, "ID fehlt, z. B. DELETE api.php/$ressource/5");
            }
            $zeile = $driver->get($id) ?? throw $nichtGefunden($id);
            $verweise->beimLoeschen($ressource, $zeile);
            $driver->delete($id);
            return Response::json(200, [
                'meldung'   => "Datensatz \"$id\" wurde gelöscht.",
                'geloescht' => $mapper->ausgabe($zeile),
            ]);

        default:
            throw new HttpFehler(405, "Methode $methode wird nicht unterstützt.",
                                 [], ['Allow' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS']);
    }
}


/* ── 3) ABLAUF ────────────────────────────────────────────────── */

// 3a) Fehler abfangen. Bis die Config gelesen ist, gilt debug = aus.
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

    // Welche Treiber gibt es? Connector gefunden (PluginFinder, src/Connector) oder in bausteine.ersetzen,
    // und die DriverFactory kennt ihn. Sucht nur, wenn der Cache fehlt oder veraltet ist.
    $bausteine = is_array($config['bausteine'] ?? null) ? $config['bausteine'] : [];
    $finder    = new PluginFinder(__DIR__ . '/cache', ($bausteine['automatischSuchen'] ?? $config['debug'] ?? false) === true);
    // bausteine.ersetzen: die Connectoren für den ConnectionManager, die Codecs für die CodecRegistry
    $ersetzen = is_array($bausteine['ersetzen'] ?? null) ? $bausteine['ersetzen'] : [];
    $eigeneConnectoren = array_filter($ersetzen, fn(mixed $k): bool => is_string($k) && is_subclass_of($k, Connector::class));
    $eigeneCodecs      = array_filter($ersetzen, fn(mixed $k): bool => is_string($k) && is_subclass_of($k, Codec::class));
    $treiberVorhanden = array_keys(array_intersect_key(
        $eigeneConnectoren + $finder->finden(__DIR__ . '/src/Connector', Connector::class),
        DriverFactory::TREIBER,
    ));

    $konfigFehler = ConfigValidator::validate($config, $treiberVorhanden);
    $debug        = ($config['debug'] ?? false) === true;
    $fehlerbehandlung = new ErrorHandler($debug);   // ab jetzt mit dem echten debug-Wert
    $fehlerbehandlung->registrieren();
    if ($konfigFehler !== []) {
        error_log('Konfiguration: ' . implode(' | ', $konfigFehler));
        throw new HttpFehler(500, 'Konfiguration fehlerhaft. Details im Server-Log'
            . ($debug ? '.' : ' oder mit API_DEBUG=1 in der Antwort.'), $konfigFehler);
    }

    // Dienste zusammenbauen. Keiner baut dabei schon eine Verbindung auf: Die öffnet erst der
    // Treiber, wenn er sie braucht. Den Connector dazu liefert der PluginFinder von oben.
    // In Schritt 8 übernimmt das Kernel::verdrahten().
    $verbindungen = new ConnectionManager($config['verbindungen'], $finder, $eigeneConnectoren);
    $codecs       = new CodecRegistry($finder, array_values($bausteine['abschalten'] ?? []), $eigeneCodecs);
    $schemaCache  = new SchemaCache(__DIR__ . '/cache/schema.php', (int) ($config['schema']['cacheSekunden'] ?? 60));
    $treiber      = new DriverFactory($verbindungen, $schemaCache, $config['ressourcen']);
    $parser       = new QueryParser($config['grenzen']['limitStandard'], $config['grenzen']['limitMaximum']);
    $erlaubteUrspruenge = array_values($config['cors']['erlaubteUrspruenge'] ?? []);
    $maxAnfrageBytes    = (int) ($config['grenzen']['maxAnfrageBytes'] ?? 5 * 1024 * 1024);
    unset($config);

    // Alles, was vom Client kommt. Body größer als maxAnfrageBytes → 413
    $request = Request::fromGlobals($maxAnfrageBytes);

    // CORS: Nur Webseiten aus cors.erlaubteUrspruenge dürfen die API per JavaScript von einer
    // ANDEREN Adresse aus aufrufen. "*" wäre ohne Anmeldung riskant: Jede Webseite, die jemand
    // im internen Netz öffnet, könnte sonst per JavaScript Daten lesen und ändern.
    $ursprung = $request->header('origin');
    if (in_array($ursprung, $erlaubteUrspruenge, true)) {
        $corsHeader += [
            'Access-Control-Allow-Origin'   => $ursprung,
            'Access-Control-Allow-Methods'  => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers'  => 'Content-Type, X-HTTP-Method-Override',
            'Access-Control-Expose-Headers' => 'Location',
        ];
    }

    // 3b) Route aus der URL lesen (Router, Route)
    //     /MyEndPoint/api.php/fahrzeuge/5  → ressource "fahrzeuge", id "5"
    //     /MyEndPoint/api/fahrzeuge/5      → dasselbe (mit der .htaccess)
    //     /MyEndPoint/fahrzeuge/5          → dasselbe (mit der .htaccess)
    //     Unbekannte Ressource oder mehr als zwei Teile → 404
    $route = (new Router($treiber->ressourcen()))->route($request);

    if ($route->art !== 'uebersicht' && $route->art !== 'ressource') {
        // _login, _hilfe, _openapi und _convert kommen mit späteren Schritten (P2 Schritt 8, P3, P4)
        throw new HttpFehler(404, "\"$route->art\" gibt es in dieser Version noch nicht.");
    }

    // 3c) Methode bestimmen und ausführen
    if ($request->methode === 'OPTIONS') {
        $antwort = Response::leer(204);   // CORS-Vorabanfrage des Browsers
    } else {
        // Body lesen: Der Codec passt zum Content-Type (JSON, Formular). Leerer Body → keine Felder.
        // Unbekannter Content-Type → 415
        $zeilen  = trim($request->body) === '' ? []
            : $codecs->fuerEingabe($request->contentType(), $request->body)->decode($request->body);
        $request = $request->mitZeilen($zeilen);
        $daten   = $zeilen[0] ?? [];
        // Formulare können nur GET/POST → gewünschte Methode aus _method, operation oder Header
        $request = $request->mitMethode($request->methodeBestimmen($daten));

        // Antwortformat: ?format=json gilt genau so, sonst der Accept-Header. Passt keins → 406,
        // und zwar BEVOR etwas gespeichert oder gelöscht wird. Die Übersicht ist immer JSON.
        $format  = $request->parameter['format'] ?? '';
        $ausgabe = match (true) {
            $route->art !== 'ressource'                => $codecs->nachTyp('json'),
            is_string($format) && trim($format) !== '' => $codecs->fuerAusgabe([strtolower(trim($format))]),
            default                                    => $codecs->fuerAusgabe($request->akzeptiert()),
        };

        $antwort = ausfuehren($request->methode, $route->ressource ?? '', $route->id,
                              FieldMapper::ohneSteuerfelder($daten), $request->parameter,
                              $request->basisUrl(), $treiber, $parser, $ausgabe);
    }
} catch (Throwable $e) {
    $antwort = $fehlerbehandlung->handle($e);
}

// 3d) Antwort ausgeben – die einzige Ausgabe der ganzen Datei
foreach ($corsHeader as $name => $wert) {
    $antwort->mitHeader($name, $wert);
}
$antwort->senden();

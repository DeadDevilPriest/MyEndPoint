# MyEndPoint – Klassenplan

Dieser Plan beschreibt **jede Datei und jede Klasse** der Version 2.0: Aufgabe, Funktionsnamen, Parameter, Rückgabe- und Wertetypen. Er enthält **keinen fertigen Code**. Wie eine Methode im Einzelnen arbeitet, wird beim jeweiligen Schritt der [Roadmap](README.md#roadmap) entschieden.

Grundlage sind die Architektur im [README](README.md#architektur-und-umbau) und der Stand von `api-2.0` nach PR #6 (Login-Datenbank). Weicht der Plan von einer Skizze im README ab, steht das unter [Festgelegt in diesem Plan](#18-festgelegt-in-diesem-plan).

---

## Inhalt

1. [Lesehilfe](#1-lesehilfe)
2. [Gemeinsame Datentypen](#2-gemeinsame-datentypen)
3. [Zusammenspiel der Klassen](#3-zusammenspiel-der-klassen)
4. [Einstieg: `api.php`](#4-einstieg-apiphp)
5. [Http](#5-http)
6. [Config](#6-config)
7. [Plugin](#7-plugin)
8. [Connection und Connector](#8-connection-und-connector)
9. [Driver und Schema](#9-driver-und-schema)
10. [Mapping](#10-mapping)
11. [Query](#11-query)
12. [Codec](#12-codec)
13. [Help](#13-help)
14. [Security](#14-security)
15. [Cli und `bin/`](#15-cli-und-bin)
16. [Sonstige Dateien und Tests](#16-sonstige-dateien-und-tests)
17. [Was am Gerüst zu ändern ist](#17-was-am-gerüst-zu-ändern-ist)
18. [Festgelegt in diesem Plan](#18-festgelegt-in-diesem-plan)
19. [Reihenfolge der Umsetzung (Phase 2)](#19-reihenfolge-der-umsetzung-phase-2)
20. [Offene Entscheidungen](#20-offene-entscheidungen)

---

## 1. Lesehilfe

### Status und Phase

| Zeichen | Bedeutung |
|---|---|
| ✅ | fertig, der Code ist im Repo |
| 🧱 | Datei liegt im Gerüst, ist aber noch leer |
| ➕ | Datei fehlt noch und wird angelegt |
| **P2**, **P3**, **P4** | Phase 2, 3 oder 4 der Roadmap |
| **S1** … **S6** | Schritt des optionalen SecurityCores |

### Regeln für alle Dateien

- Erste Zeile `<?php`, dann `declare(strict_types=1);`. Gespeichert als UTF-8 **ohne BOM** (sonst bricht PHP die Header ab).
- Eine Klasse pro Datei, Dateiname = Klassenname, Namespace passend zum Ordner (PSR-4: `Gateway\` → `src/`).
- Klassen sind `final`, außer Interfaces und `Record`. Werteobjekte haben nur `readonly`-Eigenschaften.
- **Abhängigkeiten kommen über den Konstruktor** (wie Constructor Injection bei Spring). Es gibt keine `define()`-Konstanten, kein `global` und keine `static`-Caches in Funktionen mehr. Dienste wie Verbindungen, Treiber und Registries baut nur der `Kernel` zusammen, einmal pro Request.
- **Bausteine** (Connector, Codec, Wächter) tragen die Endung im Namen (`…Connector`, `…Codec`, `…Waechter`) und haben die statischen Methoden `typ()` und `verfuegbar()`. Hilfsklassen im selben Ordner haben diese Endung nicht (z. B. `Token`, `Login`). Deshalb hält der `PluginFinder` sie nicht für Bausteine.
- **Ausnahmen** haben deutsche Namen, die sagen, was passiert ist (`VerbindungFehlgeschlagen`, `KlartextPasswort`). Sie erben von `RuntimeException`, entsprechen also den unchecked Exceptions in Java. Den HTTP-Status kennen nur `HttpFehler` und der `ErrorHandler`.
- **Namen:** Klassen und Namespaces Englisch (README). Die Methoden der Schnittstellen aus dem README behalten ihre Namen (`Driver::find`, `Connector::verbinden`, `Codec::decode`). Neue Methoden heißen Deutsch, wie die Config und die Meldungen.

### PHP-Typen, übersetzt nach Java

| PHP | Java (ungefähr) | Bedeutung |
|---|---|---|
| `int`, `float`, `string`, `bool` | `long`, `double`, `String`, `boolean` | |
| `?string` | `String`, das `null` sein darf | `null` = kein Wert |
| `int\|string` | – (am ehesten `Object`) | Union-Typ: eins von beiden |
| `mixed` | `Object` | beliebiger Wert |
| `object` | `Object` | irgendein Objekt |
| `list<T>` | `List<T>` | Array mit den Schlüsseln 0, 1, 2 … |
| `array<string, T>` | `Map<String, T>` | Array mit Text-Schlüsseln |
| `array{a: int, b: ?string}` | kleine `record`-Klasse | Array mit festen Schlüsseln („Array-Shape“) |
| `class-string<T>` | `Class<? extends T>` | Klassenname als Text |
| `callable` | Lambda, `Supplier<T>` | Funktion als Wert |
| `void` | `void` | gibt nichts zurück |
| `never` | – | kehrt nie zurück (wirft immer oder beendet das Skript) |
| `static` (Methode) | `static` | ohne Objekt aufrufbar |
| `readonly` (Eigenschaft) | `final`-Feld | nach dem Konstruktor nicht mehr änderbar |
| `self`, `static` (Rückgabe) | die eigene Klasse | |

`list<…>`, `array<…>`, `array{…}` und `class-string` sind **PHPDoc-Angaben** für IDE und PHPStan. Zur Laufzeit prüft PHP selbst nur `array`.

---

## 2. Gemeinsame Datentypen

Die API arbeitet mit Arrays (README: „alles in Arrays“). Die Formen, die immer wieder vorkommen, bekommen hier einen Namen, damit die Tabellen kurz bleiben. Im Code stehen sie als PHPDoc (`@phpstan-type`), z. B. in der Klasse, die sie erzeugt.

| Name | Form | Bedeutung |
|---|---|---|
| `Wert` | `int\|float\|string\|null` | ein Feldwert. Keine Listen oder Objekte (nur flache Datensätze), `bool` wird zu `1`/`0`, `decimal` bleibt `string` |
| `Zeile` | `array<string, Wert>` | ein Datensatz. Im Treiber mit echten Spaltennamen, nach `FieldMapper::ausgabe()` mit API-Namen |
| `Typinfo` | `array{datentyp: string, min?: int, max?: int, laenge?: int, bytes?: bool, stellen?: int, nachkomma?: int, werte?: list<string>, mehrfach?: bool, format?: string}` | Ergebnis von `TypeCaster::fromSql()` ✅. `datentyp` ist `int`, `float`, `decimal`, `string`, `bool` oder `datetime` |
| `Verweis` | `array{ressource: string, spalte: string}` | Feld zeigt auf eine andere Ressource |
| `Feldinfo` | `Typinfo` + `array{typ: string, pk: bool, auto: bool, null: bool, pflicht: bool, verweis: ?Verweis}` | ein Feld, wie es heute in der Übersicht steht ✅. Dazu 🔜 aus der Config: `name`, `spalte`, `aliase`, `versteckt`, `nurLesen`, `nurSchreiben`, `beschreibung` |
| `Schema` | `array{quelle: string, pk: ?string, felder: array<string, Feldinfo>, beschreibung: ?string}` | Ergebnis von `Driver::schema()`. Die Schlüssel von `felder` sind die echten Spaltennamen |
| `Ergebnisliste` | `array{daten: list<Zeile>, gesamt: int}` | Ergebnis von `Driver::find()` |
| `Seite` | `array{gesamt: int, limit: int, offset: int}` | Seitenangaben einer Liste |
| `Bedingung` | `array{feld: string, op: string, wert: Wert\|list<Wert>}` | ein Filter. `op`: `eq`, `like` ✅, dazu 🔜 P3 `ne`, `gt`, `gte`, `lt`, `lte`, `in` |
| `Sortierung` | `array{feld: string, absteigend: bool}` | eine Sortierangabe |
| `Config` | `array` | Rückgabe von `config/gateway.php`: `debug`, `grenzen`, `cors`, `verbindungen`, `ressourcen`, `sicherheit`, 🔜 `bausteine` |
| `Verbindungsconfig` | `array{treiber: string, dsn?: string, user?: string, pass?: string, uri?: string, datenbank?: string, ordner?: string, format?: string}` | ein Eintrag aus `verbindungen` |
| `Ressourcenconfig` | `array{verbindung: string, quelle: string, beschreibung?: string, aktionen?: string, felder?: array, verweise?: array<string, string>, sicherheit?: list<string>, filterbar?: list<string>, sortierbar?: list<string>}` | ein Eintrag aus `ressourcen` |
| `Konto` | `array{id: int\|string, name: string, email: string}` | ein Konto aus der Login-Tabelle ✅ |
| `Tokeninhalt` | `array{k: int\|string, n: string, exp: int}` | Inhalt eines Tokens ✅ (Konto-ID, Name, Ablauf als Unix-Zeit) |
| `Hilfe` | `array{titel: string, beschreibung: ?string, abschnitte: list<array{titel: string, text?: string, tabelle?: list<array<string, string>>, beispiele?: list<string>}>}` | Inhalt eines Hilfe-Befehls (P3) |

---

## 3. Zusammenspiel der Klassen

### Ablauf eines Requests

Die zwölf Schritte aus dem README und die Klasse, die jeweils zuständig ist:

```
api.php
 └─ Kernel::handle(Request)
     1  Request::fromGlobals()           Größe prüfen                    413
     2  Router::route()                  Pfad → Route                    404
     3  Request::methodeBestimmen()      _method, operation, Override    400
     4  SecurityCore::pruefen()          nur wenn aktiv → Kontext        401 / 403 / 404
     5  HelpController                   bei _hilfe: Hilfe, fertig
     6  ActionGuard::pruefen()           aktionen der Ressource          405
     7  CodecRegistry → Codec::decode()  Body → Zeilen                   400 / 415
     8  FieldMapper::eingabe()           Namen, Pflicht, Typen           400
        ReferenceChecker                 Verweise prüfen                 400 / 409
     9  DriverFactory → Driver           lesen, schreiben                404 / 409
    10  FieldMapper::ausgabe()           versteckte Felder entfernen
    11  Codec::encodeListe/-Einzeln()    Zeilen → Ausgabeformat          406
    12  Response::senden()
     Ausnahme in irgendeinem Schritt → ErrorHandler::handle() → Response
```

Den Body dekodiert der Kernel **einmal**, bevor die Methode feststeht. HTML-Formulare schicken `_method` nämlich im Body mit.

### Wer kennt wen

```
Kernel
 ├─ ConfigLoader, ConfigValidator                  Config laden und prüfen
 ├─ ErrorHandler                                   Ausnahmen → Response
 ├─ Router → Route
 ├─ SecurityCore (nur wenn nötig) → Waechter … → Kontext, Principal
 ├─ ActionGuard
 └─ Controller (Resource, Overview, Login, Help, OpenApi, Convert)
      ├─ CodecRegistry ──→ PluginFinder ──→ JsonCodec, FormCodec, CsvCodec …
      ├─ QueryParser → Query
      ├─ FieldMapper → TypeCaster
      ├─ ReferenceChecker → DriverFactory
      └─ DriverFactory → PdoDriver | MongoDriver | FileDriver
                           ├─ SchemaCache
                           └─ ConnectionManager → PluginFinder → PdoConnector, MongoConnector, FileConnector
```

Kein Pfeil zeigt zurück. Treiber kennen kein HTTP, Codecs kennen keine Datenbank, und der `ConnectionManager` kennt keine Abfragen.

---

## 4. Einstieg: `api.php`

**Status:** ✅ Version 1 (≈ 950 Zeilen in Funktionen). **Ziel P2:** nur noch Einstiegspunkt.

**Aufgabe heute:** alles, Abschnitt 1–6.
**Aufgabe am Ende von P2:**
1. Autoloader laden (`vendor/autoload.php`, sonst den eingebauten PSR-4-Lader).
2. `ErrorHandler` registrieren.
3. `Kernel` mit dem Projektordner erzeugen.
4. `handle(Request::fromGlobals(…))` aufrufen und die Antwort mit `senden()` ausgeben.

Die Datei bleibt, damit `api.php/<ressource>/<id>`, die Formulare und `client/index.php` unverändert funktionieren.

### Von der Funktion zur Klasse

| Heute in `api.php` | Wird zu |
|---|---|
| `antwort()` | `Http\Response::json()` / `leer()` + `senden()` |
| `fehler()` | `throw new Http\HttpFehler(…)` |
| `exceptionBehandeln()` | `Http\ErrorHandler::handle()` |
| `db()`, `loginDb()` | `Connection\ConnectionManager::get('fahrzeuge')` bzw. `get('login')` |
| `bezeichner()` | `Driver\PdoDriver::bezeichner()` (privat) |
| `spalten()`, `primaerschluessel()`, `primaerschluesselNamen()` | `Driver\PdoDriver::schema()` + `Schema\SchemaCache` |
| `spalteFinden()`, `namenAngleichen()`, `felderPruefen()`, `ohneSteuerfelder()` | `Mapping\FieldMapper` |
| `holen()`, `liste()`, `anlegen()`, `aendern()`, `loeschen()` | `Driver\PdoDriver::get/find/create/update/delete` |
| Filter, `limit`, `offset`, `sort` in `liste()` | `Query\QueryParser::parse()` → `Query\Query` |
| `verwendungPruefen()`, Verweis-Prüfung in `felderPruefen()` | `Mapping\ReferenceChecker` |
| `MYSQL_FEHLER` | Konstante `PdoDriver::FEHLER` |
| `eingabeLesen()` | `Http\Request` (Body) + `Codec\JsonCodec` / `Codec\FormCodec` |
| `headerLesen()` | `Http\Request::header()` |
| `anmelden()`, `loginFehler()` | `Http\Controller\LoginController` (+ `Security\Login`, `Security\Token` ✅) |
| `angemeldetesKonto()` | `Security\TokenWaechter::pruefen()` |
| 6a (Config laden, Konstanten, CORS) | `Http\Kernel` |
| 6b (Route) | `Http\Router` → `Http\Route` |
| 6c (Methode, Override) | `Http\Request::methodeBestimmen()` |
| 6d (Anmeldung) | `Http\Kernel` + `TokenWaechter`, ab S1 über den `SecurityCore` |
| 6e (Übersicht) | `Http\Controller\OverviewController` |
| 6f, 6g (Operation, Antwort) | `Http\Controller\ResourceController` |

---

## 5. Http

Namespace `Gateway\Http`. Alles, was mit HTTP zu tun hat: Request lesen, Route finden, Antwort bauen, Fehler ausgeben.

### `Kernel` — `src/Http/Kernel.php` 🧱 P2

**Aufgabe:** baut pro Request alle Dienste einmal zusammen und führt die zwölf Schritte aus. Er ist der einzige Ort, an dem Dienste mit `new` verdrahtet werden. Sicherheitsklassen lädt er nur, wenn sie gebraucht werden.

**Konstruktor:** `string $projektOrdner` (der Ordner mit `config/`, `cache/` und `src/`)

| Eigenschaft | Typ | Bedeutung |
|---|---|---|
| `projektOrdner` | `string` | readonly |
| `config` | `Config` | nach `konfigurieren()` gesetzt |
| `finder` | `PluginFinder` | sucht Bausteine, erst bei Bedarf |
| `verbindungen` | `ConnectionManager` | eine Instanz pro Request |
| `treiber` | `DriverFactory` | |
| `codecs` | `CodecRegistry` | |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request` | `Response` | führt den Ablauf aus. Fängt jede Ausnahme und gibt sie an den `ErrorHandler` |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `konfigurieren` | – | `void` | `ConfigLoader::load()` und `ConfigValidator::validate()`. Ist die Fehlerliste nicht leer → `ConfigFehler` |
| `verdrahten` | – | `void` | erzeugt `PluginFinder`, `ConnectionManager`, `SchemaCache`, `DriverFactory`, `CodecRegistry`. Keiner baut dabei schon eine Verbindung auf |
| `sicherheit` | `Request $request, Route $route` | `Kontext` | `SecurityCore` nur, wenn `SecurityCore::noetig()`. Sonst `Kontext::anonym()` |
| `controllerFuer` | `Route $route` | `Controller` | wählt den Controller zur Art der Route |
| `cors` | `Request $request, Response $antwort` | `Response` | `Access-Control-*`, `Vary` und `Cache-Control` wie heute in 6a. Bei aktiver Sicherheit kommt der Header-Name dazu |

**Wirft:** nichts nach außen. Jede Ausnahme wird zur `Response`.

### `Request` — `src/Http/Request.php` 🧱 P2

**Aufgabe:** alles, was vom Client kommt, als unveränderliches Objekt. Außer `fromGlobals()` liest kein Teil der API `$_SERVER`, `$_GET`, `$_POST` oder `php://input`.

| Eigenschaft (readonly) | Typ | Bedeutung |
|---|---|---|
| `methode` | `string` | wie gesendet, groß geschrieben. `HEAD` wird zu `GET` |
| `pfad` | `string` | URL-Pfad ohne Query, dekodiert |
| `skript` | `string` | `SCRIPT_NAME`, z. B. `/MyEndPoint/api.php` |
| `parameter` | `array<string, string\|array>` | Query-Parameter (`$_GET`) |
| `header` | `array<string, string>` | alle Header, Namen klein geschrieben |
| `body` | `string` | roher Body. Bei `multipart/form-data` aus `$_POST` nachgebaut (urlencoded), damit jeder Codec nur Text bekommt |
| `https` | `bool` | |
| `clientIp` | `string` | `REMOTE_ADDR`. `X-Forwarded-For` wertet nur der `IpWaechter` aus |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `fromGlobals` (static) | `int $maxBytes` | `self` | baut den Request aus den Superglobals. Body größer als `$maxBytes` → `HttpFehler` 413 |
| `header` | `string $name` | `string` | Header ohne Rücksicht auf Groß-/Kleinschreibung, auch `REDIRECT_HTTP_*` (FastCGI). `''`, wenn er fehlt |
| `contentType` | – | `string` | MIME-Type ohne `; charset=…`, klein |
| `akzeptiert` | – | `list<string>` | gewünschte Formate: zuerst `?format=`, dann der `Accept`-Header nach q-Wert sortiert |
| `methodeBestimmen` | `array<string, mixed> $felder` | `string` | bei `POST` aus `_method`, `operation` oder `X-HTTP-Method-Override` (`UPDATE` → `PUT`). Unbekannt → `HttpFehler` 400 |
| `mitMethode` | `string $methode` | `self` | Kopie mit der Methode aus `methodeBestimmen()` |
| `basisUrl` | – | `string` | `http(s)://host/…/api.php` für Links und `Location` |

### `Route` — `src/Http/Route.php` ➕ P2

**Aufgabe:** Ergebnis des Routers, ein Werteobjekt.

| Eigenschaft (readonly) | Typ | Bedeutung |
|---|---|---|
| `art` | `string` | `uebersicht`, `ressource`, `login`, `hilfe`, `openapi` oder `convert` |
| `ressource` | `?string` | Name aus `ressourcen`, klein |
| `id` | `?string` | zweites Segment, noch ungeprüft. Den Typ prüft der Treiber |
| `thema` | `?string` | bei `hilfe`: Name einer Ressource oder `filter`, `formate`, `fehler` |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `mitId` | – | `bool` | wurde eine ID angegeben? |

### `Router` — `src/Http/Router.php` 🧱 P2

**Aufgabe:** macht aus dem Pfad eine `Route`.

**Konstruktor:** `list<string> $ressourcen` (Namen aus der Config)

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `route` | `Request $request` | `Route` | schneidet `api.php`, `api` bzw. den Ordner ab, zerlegt den Rest mit `explode('/')` und ordnet ihn zu. `?_hilfe` → Hilfe. Unbekannte Ressource oder mehr als zwei Segmente → `HttpFehler` 404 mit Hinweis auf den Aufbau |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `segmente` | `string $pfad, string $skript` | `list<string>` | der Pfad nach dem Skript, ohne leere Teile |
| `reserviert` | `string $segment` | `?string` | `_login` → `login`, `_hilfe` → `hilfe`, `_openapi` → `openapi`, `_convert` → `convert`. Sonst `null` |

### `Response` — `src/Http/Response.php` 🧱 P2

**Aufgabe:** sammelt Status, Header und Body und gibt sie am Ende einmal aus. Bis dahin wird nichts gesendet, deshalb lässt sich jede Antwort testen.

| Eigenschaft | Typ | Bedeutung |
|---|---|---|
| `status` | `int` | HTTP-Status |
| `header` | `array<string, string>` | Name → Wert |
| `body` | `string` | fertiger Inhalt |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `json` (static) | `int $status, mixed $daten` | `self` | JSON ohne `\u`-Umlaute, `Content-Type: application/json; charset=utf-8` |
| `leer` (static) | `int $status = 204` | `self` | ohne Body, z. B. für `OPTIONS` |
| `roh` (static) | `int $status, string $body, string $mimeType` | `self` | fertiger Text, z. B. eine CSV-Ausgabe oder die Text-Hilfe |
| `mitHeader` | `string $name, string $wert` | `self` | setzt oder überschreibt einen Header, verkettbar |
| `status` | – | `int` | für Tests und Kernel |
| `body` | – | `string` | für Tests |
| `headerWert` | `string $name` | `?string` | für Tests |
| `senden` | `bool $ohneBody = false` | `void` | `http_response_code()`, `header()`, `echo`. Bei `HEAD` ohne Body |

### `HttpFehler` — `src/Http/HttpFehler.php` ➕ P2

**Aufgabe:** Ausnahme für jede Antwort mit Fehlercode. Ersetzt `fehler()`, das heute sofort ausgibt und das Skript beendet.

**Erbt von:** `RuntimeException`
**Konstruktor:** `int $status, string $meldung, list<string> $details = [], array<string, string> $header = []` (z. B. `Allow`, `Retry-After`)

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `status` | – | `int` | HTTP-Status |
| `details` | – | `list<string>` | genauere Angaben, z. B. ein Eintrag pro falschem Feld |
| `header` | – | `array<string, string>` | zusätzliche Header für die Antwort |

### `ErrorHandler` — `src/Http/ErrorHandler.php` 🧱 P2

**Aufgabe:** macht aus jeder Ausnahme eine `Response` im Format `{fehler, details, hilfe}` und loggt sie, ohne Passwörter preiszugeben.

**Konstruktor:** `bool $debug`, `?HelpBuilder $hilfe = null` (ab P3 für den `hilfe`-Link)

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `registrieren` | – | `void` | `set_exception_handler()` und `set_error_handler()` (Warnung → `ErrorException`), damit auch Fehler vor dem Kernel als JSON ankommen |
| `handle` | `Throwable $e` | `Response` | ordnet zu, siehe unten |

| Ausnahme | Antwort |
|---|---|
| `HttpFehler` | ihr Status, ihre Meldung, Details und Header |
| `ConfigFehler` | 500 „Konfiguration fehlerhaft“, die Liste nur bei `debug` |
| `VerbindungFehlgeschlagen` | 503 „Datenbank nicht erreichbar“ |
| `PDOException`, die der Treiber nicht übersetzt hat | 500, die Meldung nur bei `debug` |
| alles andere | 500 |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `loggen` | `Throwable $e` | `void` | `error_log()` mit Klasse, Meldung, Datei und Zeile. **Nie** `getTraceAsString()`: Unter PHP 8.1 kann im Stacktrace das DB-Passwort stehen |

### `ActionGuard` — `src/Http/ActionGuard.php` 🧱 P3

**Aufgabe:** prüft die `aktionen` einer Ressource (`c`, `r`, `u`, `d`). Gilt für alle Aufrufer, auch ohne SecurityCore, und ist die Obergrenze für Rollen (S4).

**Konstruktor:** `array<string, string> $aktionen` (Ressource → Buchstaben, Standard `crud`)

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `aktion` (static) | `string $methode` | `string` | `GET` → `r`, `POST` → `c`, `PUT`/`PATCH` → `u`, `DELETE` → `d` |
| `erlaubt` | `string $ressource` | `string` | erlaubte Buchstaben, z. B. `r` |
| `pruefen` | `string $ressource, string $methode` | `void` | nicht erlaubt → `HttpFehler` 405 mit `Allow`-Header |
| `allow` | `string $ressource, bool $mitId` | `string` | Inhalt für den `Allow`-Header, z. B. `GET, OPTIONS` |

### `Controller` — `src/Http/Controller/Controller.php` (Interface) 🧱 P2

**Aufgabe:** gemeinsame Schnittstelle aller Controller. Liegt heute als `src/Http/Controller.php` (mit BOM und Tippfehler) im Gerüst und wird verschoben, siehe [Abschnitt 17](#17-was-am-gerüst-zu-ändern-ist).

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | bearbeitet die Route |

### `ResourceController` — `src/Http/Controller/ResourceController.php` ➕ P2

**Aufgabe:** CRUD einer Ressource (heute 6f und 6g). Kennt Treiber, Mapper und Codecs, aber kein SQL.

**Konstruktor:** `DriverFactory $treiber`, `CodecRegistry $codecs`, `QueryParser $parser`, `ReferenceChecker $verweise`, `array<string, Ressourcenconfig> $ressourcen`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | verteilt nach Methode, sonst 405 |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `liste` | `string $ressource, Request $request, Kontext $kontext` | `Response` | `QueryParser` → `Driver::find()` → `FieldMapper::ausgabe()` → `Codec::encodeListe()`. P3: Header `X-Total-Count`, `X-Limit`, `X-Offset` |
| `holen` | `string $ressource, string $id, Kontext $kontext` | `Response` | `Driver::get()`, `null` → 404 |
| `anlegen` | `string $ressource, Request $request, Kontext $kontext` | `Response` | dekodieren → `eingabe(neu: true)` → `beimSpeichern()` → `create()` → 201 mit `Location`. Mit ID → 405 |
| `aendern` | `string $ressource, string $id, Request $request, Kontext $kontext` | `Response` | `eingabe(neu: false)` → `beimSpeichern()` → `update()`. Ohne ID → 400 |
| `loeschen` | `string $ressource, string $id, Kontext $kontext` | `Response` | `get()` → `beimLoeschen()` → `delete()` → `{meldung, geloescht}`. Ohne ID → 400 |
| `treiberFuer` | `string $ressource, Kontext $kontext` | `Driver` | Verbindung aus dem Kontext (eigene Datenbank pro Kunde, S3b) oder von der Ressource |
| `mapperFuer` | `string $ressource, Driver $treiber` | `FieldMapper` | `new FieldMapper($treiber->schema(), …felder)` |

### `OverviewController` — `src/Http/Controller/OverviewController.php` ➕ P2

**Aufgabe:** `GET api.php` ohne Ressource (heute 6e): alle Ressourcen mit URL und Feldern, dazu `angemeldet`, wenn jemand angemeldet ist. Ab S4 nur die Ressourcen, die die Rolle sieht.

**Konstruktor:** `DriverFactory $treiber`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | `{hilfe, angemeldet?, ressourcen: {name: {url, felder: array<string, Feldinfo>}}}` |

### `LoginController` — `src/Http/Controller/LoginController.php` ➕ P2

**Aufgabe:** `POST api.php/_login` (heute `anmelden()` und `loginFehler()`). Prüft Benutzername oder E-Mail und Passwort und gibt einen Token aus. Ab S5 auch einen Kundenschlüssel.

**Konstruktor:** `array $sicherheit` (der Block `sicherheit` der Config), `ConnectionManager $verbindungen`, `bool $debug`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | Anmeldung aus → 404. Nicht `POST` oder mit ID → 405 (`Allow: POST`). `login` oder `passwort` fehlt → 400. Falsch → 401 (bei Klartext-Passwort mit Hinweis, nur bei `debug`). Richtig → 200 `{token, gueltigBis, benutzer{name, email}}` mit `Cache-Control: no-store` |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `loginFehler` | `PDOException $e` | `HttpFehler` | MySQL-Fehler 1049, 1054, 1146 → 500 „Die Login-Datenbank passt nicht zur Konfiguration …“ |

### `OpenApiController` — `src/Http/Controller/OpenApiController.php` ➕ P3

**Aufgabe:** `GET api.php/_openapi` liefert die OpenAPI-Beschreibung, erzeugt aus dem Schema. Ersetzt die handgeschriebene `openapi.yaml`.

**Konstruktor:** `OpenApiBuilder $builder`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | `Response::json(200, $builder->build($kontext))` |

### `ConvertController` — `src/Http/Controller/ConvertController.php` ➕ P4

**Aufgabe:** `POST api.php/_convert` wandelt eine Datei um, ohne etwas zu speichern (z. B. CSV rein, XML raus).

**Konstruktor:** `CodecRegistry $codecs`, `array<string, int> $maxBytesProFormat`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | Codec nach `Content-Type` dekodiert, Codec nach `Accept` kodiert. Zu groß für das Format → 413 |

---

## 6. Config

Namespace `Gateway\Config`.

### `ConfigLoader` — `src/Config/ConfigLoader.php` ✅

**Aufgabe:** liest `config/.env` und `config/gateway.php` und gibt das Config-Array zurück. Setzt nichts per `putenv()`.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `load` (static) | `string $ordner` | `Config` | `.env` lesen, `$env` an `gateway.php` übergeben, BOM erkennen. Fehlt `.env` oder `gateway.php`, hat `gateway.php` ein BOM oder gibt kein Array zurück → Ausnahme mit klarer Meldung |
| `readEnv` (static) | `string $datei` | `array<string, string>` | Zeilen `NAME=Wert`, Kommentare mit `#`, Anführungszeichen. Falsche Zeile → Ausnahme mit Zeilennummer |

**Änderung P2:** wirft `ConfigFehler` statt `RuntimeException`.

### `ConfigValidator` — `src/Config/ConfigValidator.php` ✅

**Aufgabe:** prüft die Config vor dem ersten Request. Eine leere Liste bedeutet: alles in Ordnung. Ist sie nicht leer, startet die API nicht (fail closed).

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `validate` (static) | `Config $config` | `list<string>` | alle Fehler als deutsche Sätze |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `sicherheit` (static) | `mixed $sicherheit, array $verbindungen, array $ressourcen` | `list<string>` | Login-Tabelle nie als Ressource; bei `aktiv`: Login-Einstellungen, Header, `TOKEN_SECRET` ≥ 32 Zeichen, Gültigkeit ≥ 60 s |
| `text` (static) | `mixed $wert` | `string` | Wert für Meldungen lesbar machen |

| Konstante | Typ | Inhalt |
|---|---|---|
| `TREIBER` | `list<string>` | `['pdo']`. Entfällt in P2, siehe unten |

**Änderungen:**

| Phase | Änderung |
|---|---|
| P2 | neue Signatur `validate(Config $config, list<string> $treiber): list<string>`. `$treiber` sind die Typen der gefundenen Connectoren, statt fest `['pdo']` |
| P2 | Regel „alle Ressourcen auf einer Verbindung“ fällt weg (mehrere Verbindungen) |
| P2 | `bausteine.ersetzen`: Klasse existiert und setzt das passende Interface um |
| P3 | `aktionen` nur aus `c`, `r`, `u`, `d`. `verweise` zeigen auf existierende Ressourcen |
| S1 | Wächter gefunden, Abhängigkeiten erfüllt, Einstellungen vollständig |
| S3b | jede `verbindung` eines Kunden existiert |

Damit die Klasse übersichtlich bleibt, wird `validate()` in private Teilprüfungen aufgeteilt: `grenzen()`, `cors()`, `verbindungen()`, `ressourcen()`, `bausteine()`, `sicherheit()`. Jede gibt `list<string>` zurück.

### `ConfigFehler` — `src/Config/ConfigFehler.php` ➕ P2

**Aufgabe:** Ausnahme für eine fehlerhafte Config. Wird zur Antwort 500.

**Erbt von:** `RuntimeException`
**Konstruktor:** `list<string> $fehler`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `fehler` | – | `list<string>` | alle Gründe (in der Antwort nur bei `debug`) |

---

## 7. Plugin

### `PluginFinder` — `src/Plugin/PluginFinder.php` 🧱 P2

**Aufgabe:** findet Bausteine, indem er einen Ordner durchsucht: Connectoren, Codecs und Wächter. Das Ergebnis speichert er in `cache/bausteine-<md5>.php`. In der Entwicklung sucht er neu, sobald sich der Ordner ändert. In Produktion sucht er nur auf Befehl.

**Konstruktor:** `string $cacheOrdner`, `bool $automatischSuchen`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `finden` | `string $ordner, string $interface` | `array<string, class-string>` | Typ → Klasse. Aus dem Cache oder neu gesucht |
| `neuSuchen` | `string $ordner, string $interface` | `array<string, class-string>` | sucht immer und schreibt den Cache (für `bin/bausteine-aktualisieren.php`) |
| `pruefen` | `string $ordner, string $interface` | `list<string>` | Meldungen: doppelter `typ()`, Datei ohne gültigen Baustein, fehlende Abhängigkeit (für `bin/config-pruefen.php`, P4) |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `suchen` | `string $ordner, string $interface` | `array{gefunden: array<string, class-string>, meldungen: list<string>}` | `glob("*<Endung>.php")`, `class_exists()`, Reflection (instanziierbar, setzt das Interface um), `verfuegbar()` |
| `cacheDatei` | `string $interface` | `string` | Pfad der Cache-Datei für dieses Interface |
| `cacheAktuell` | `string $datei, string $ordner` | `bool` | `filemtime()` von Cache und Ordner vergleichen |
| `cacheSchreiben` | `string $datei, array $daten` | `void` | atomar: Temp-Datei, dann `rename()`. Nicht beschreibbar → Warnung ins Log |

| Ordner | Interface | Endung |
|---|---|---|
| `src/Connector/` | `Connector\Connector` | `…Connector.php` |
| `src/Codec/` | `Codec\Codec` | `…Codec.php` |
| `src/Security/` | `Security\Waechter` | `…Waechter.php` |

---

## 8. Connection und Connector

### `ConnectionManager` — `src/Connection/ConnectionManager.php` 🧱 P2

**Aufgabe:** baut Verbindungen auf, erst wenn ein Treiber sie braucht, und höchstens eine pro Request und Verbindungsname. Abfragen stellt er keine. Ersetzt `db()` und `loginDb()`: Die Login-Verbindung ist einfach die Verbindung `login`.

**Konstruktor:**
- `array<string, Verbindungsconfig> $verbindungen` (aus der Config)
- `?PluginFinder $finder` (`null` heißt: nur die Liste `$ersetzen`, für Schritt 1 von P2 und für Tests)
- `array<string, class-string<Connector>> $ersetzen = []` (`bausteine.ersetzen`)

| Eigenschaft | Typ | Bedeutung |
|---|---|---|
| `offen` | `array<string, object>` | schon aufgebaute Verbindungen dieses Requests |
| `connectoren` | `?array<string, class-string<Connector>>` | vom `PluginFinder`, erst bei Bedarf |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `get` | `string $name` | `object` | die Verbindung (`PDO`, `MongoDB\Database` oder `SplFileInfo`). Beim ersten Aufruf aufbauen, danach wiederverwenden |
| `hat` | `string $name` | `bool` | Ist die Verbindung konfiguriert? |
| `schluessel` | `string $name` | `string` | eindeutiger Name für Caches: Treiber + DSN, URI oder Ordner, **ohne** Benutzer und Passwort |
| `schliessen` | – | `void` | alle offenen Verbindungen verwerfen (Worker-Modus, Tests) |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `aufbauen` | `string $name` | `object` | Connector wählen (`ersetzen` vor gefunden), `verbinden()`. Fehler abfangen, nur `getMessage()` loggen → `VerbindungFehlgeschlagen` |
| `connectoren` | – | `array<string, class-string<Connector>>` | fragt den `PluginFinder` einmal |

**Wirft:** `ConfigFehler` (Name oder Treiber unbekannt), `VerbindungFehlgeschlagen` (→ 503)

### `VerbindungFehlgeschlagen` — `src/Connection/VerbindungFehlgeschlagen.php` 🧱 P2

**Aufgabe:** Ausnahme, wenn die Datenbank nicht erreichbar ist. Wird zur Antwort 503. Die Meldung enthält weder Host noch Benutzer noch Passwort.

**Erbt von:** `RuntimeException`
**Konstruktor:** `string $verbindung`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `verbindung` | – | `string` | Name der Verbindung aus der Config |

### `Connector` — `src/Connector/Connector.php` (Interface) 🧱 P2

**Aufgabe:** Schnittstelle für jedes Backend. Ein Connector baut nur die Verbindung auf.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `typ` (static) | – | `string` | so heißt er in der Config (`treiber`) |
| `verfuegbar` (static) | – | `bool` | Sind die nötige Extension und Bibliothek da? |
| `verbinden` | `Verbindungsconfig $config` | `object` | baut die Verbindung auf, wirft bei Fehler |

### Connector-Bausteine

| Datei | Status | `typ()` | `verfuegbar()` prüft | `verbinden()` liefert | braucht aus der Config |
|---|---|---|---|---|---|
| `PdoConnector.php` | 🧱 P2 | `pdo` | Extension `pdo` und mindestens ein PDO-Treiber (`PDO::getAvailableDrivers()`) | `PDO` mit `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES = false`, nicht persistent | `dsn`, `user`, `pass` |
| `MongoConnector.php` | 🧱 P4 | `mongo` | Extension `mongodb` und Klasse `MongoDB\Client` | `MongoDB\Database` | `uri`, `datenbank` |
| `FileConnector.php` | 🧱 P4 | `datei` | immer `true` | `SplFileInfo` des Ordners. Prüft, ob er existiert und lesbar ist | `ordner`, `format` |

---

## 9. Driver und Schema

### `Driver` — `src/Driver/Driver.php` (Interface) 🧱 P2

**Aufgabe:** Schnittstelle für Abfragen an ein Backend, jeweils für **eine** Ressource. Ein Treiber arbeitet mit echten Spaltennamen und übersetzt seine Fehler in `HttpFehler`. Ersetzt den ersten Entwurf `api_outerlayer/DataSource.php`.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `schema` | – | `Schema` | Felder, Typen, Primärschlüssel, Verweise, Kommentare |
| `find` | `Query $query` | `Ergebnisliste` | Liste mit Filter, Sortierung und Seite |
| `get` | `string $id` | `?Zeile` | `null` = gibt es nicht, auch bei einer ID mit falschem Typ |
| `create` | `Zeile $zeile` | `Zeile` | der gespeicherte Datensatz mit neuer ID |
| `update` | `string $id, Zeile $zeile` | `Zeile` | der Datensatz nach dem Ändern. ID unbekannt → `HttpFehler` 404 |
| `delete` | `string $id` | `bool` | `false` = gab es nicht |
| `count` | `array<string, Wert> $gleich` | `int` | Anzahl der Datensätze mit genau diesen Werten (für die Verweis-Prüfung) |
| `faehigkeiten` | – | `array<string, bool>` | z. B. `['transaktionen' => true]`. Ohne Transaktionen nimmt die API beim Anlegen keine Liste an (P3: alle oder keiner) |
| `transaktion` (P3) | `callable $arbeit` | `mixed` | führt `$arbeit` in einer Transaktion aus |

### `DriverFactory` — `src/Driver/DriverFactory.php` 🧱 P2

**Aufgabe:** gibt den Treiber für eine Ressource zurück. Die API sagt nicht „baue die Verbindung auf“, sondern „gib mir den Treiber für `fahrzeuge`“.

**Konstruktor:** `ConnectionManager $verbindungen`, `SchemaCache $schemaCache`, `array<string, Ressourcenconfig> $ressourcen`

| Konstante | Typ | Inhalt |
|---|---|---|
| `TREIBER` | `array<string, class-string<Driver>>` | `pdo` → `PdoDriver`, `mongo` → `MongoDriver`, `datei` → `FileDriver` |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `fuer` | `string $ressource, ?string $verbindung = null` | `Driver` | Treiber für eine Ressource. `$verbindung` ersetzt die Verbindung der Ressource (eigene Datenbank pro Kunde, S3b). Wird pro Request wiederverwendet |
| `ressourcen` | – | `list<string>` | alle Ressourcennamen |
| `schemaAlle` | `?string $verbindung = null` | `array<string, Schema>` | Schema aller Ressourcen (für Übersicht, Hilfe, OpenAPI und `ReferenceChecker`) |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `erzeugen` | `string $ressource, string $verbindung` | `Driver` | Treiberklasse nach dem `treiber` der Verbindung wählen und erzeugen |

**Wirft:** `ConfigFehler` (unbekannte Ressource oder unbekannter Treiber)

### `PdoDriver` — `src/Driver/PdoDriver.php` 🧱 P2

**Aufgabe:** alles SQL für MariaDB und MySQL. Werte gehen nur über Prepared Statements, Tabellen- und Spaltennamen kommen nur aus Config und Schema und stehen in Backticks.

**Konstruktor:**
- `ConnectionManager $verbindungen`, `string $verbindung` (Name, die Verbindung wird erst beim ersten Zugriff aufgebaut)
- `string $ressource`, `Ressourcenconfig $config`
- `array<string, string> $quellen` (Ressource → Tabelle, alle Ressourcen dieser Verbindung, für Verweise und die Namensregel)
- `SchemaCache $cache`

| Konstante | Typ | Inhalt |
|---|---|---|
| `FEHLER` | `array<int, array{0: int, 1: string}>` | MySQL-Fehlercode → `[HTTP-Status, Meldung]`, z. B. 1062 → 409 „Wert existiert schon“. Heute `MYSQL_FEHLER` |

**Öffentliche Methoden:** alle aus `Driver`.

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `pdo` | – | `PDO` | holt die Verbindung beim `ConnectionManager` |
| `schemaLesen` | – | `Schema` | `SHOW FULL COLUMNS` + `TypeCaster::fromSql()`. Spaltenkommentare werden P3 zur `beschreibung` |
| `verweiseLesen` | `array<string, Feldinfo> $felder` | `array<string, Feldinfo>` | Fremdschlüssel aus `INFORMATION_SCHEMA`, danach die Namensregel |
| `primaerschluesselNamen` | – | `array<string, Verweis>` | Primärschlüssel aller Tabellen in `$quellen`. Doppelte Namen fallen weg |
| `idPruefen` | `string $id` | `int\|string\|null` | ID mit dem `TypeCaster` auf den Typ des Primärschlüssels bringen. Passt nicht → `null` (→ 404) |
| `where` | `list<Bedingung> $filter, list<Wert> &$werte` | `string` | `WHERE …` mit `?`-Platzhaltern. `*` → `LIKE`, dabei `%` und `_` maskieren |
| `orderBy` | `list<Sortierung> $sort` | `string` | ohne Angabe nach dem Primärschlüssel, damit Seiten stabil bleiben |
| `bezeichner` | `string $name` | `string` | Name in Backticks, `` ` `` verdoppelt |
| `fehlerUebersetzen` | `PDOException $e` | `Throwable` | bekannter Code → `HttpFehler`, sonst die Ausnahme unverändert (→ 500) |

> PostgreSQL und SQLite (🔜) brauchen andere Anführungszeichen und lesen das Schema anders als `SHOW COLUMNS`. `bezeichner()` und `schemaLesen()` werden dann nach dem DSN-Präfix unterschieden.

### `MongoDriver` — `src/Driver/MongoDriver.php` 🧱 P4

**Aufgabe:** Abfragen an MongoDB. MongoDB hat kein Schema, deshalb stehen alle Felder in der Config.

**Konstruktor:** `ConnectionManager $verbindungen`, `string $verbindung`, `string $ressource`, `Ressourcenconfig $config`

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `collection` | – | `MongoDB\Collection` | Collection `quelle` aus der Datenbank der Verbindung |
| `filterUebersetzen` | `list<Bedingung> $filter` | `array` | `eq` → Wert, `gt` → `$gt`, `like` → `$regex` (mit `preg_quote()`), `in` → `$in` |
| `idUmwandeln` | `string $id` | `MongoDB\BSON\ObjectId\|string\|null` | ID in den Typ von `_id` bringen. Passt nicht → `null` |
| `dokumentZuZeile` | `array\|object $dokument` | `Zeile` | nur die oberste Ebene, `ObjectId` → Text, Datum → `Y-m-d H:i:s` |
| `fehlerUebersetzen` | `Throwable $e` | `Throwable` | 11000 (doppelter Schlüssel) → 409 |

Das Schema kommt aus `ressourcen.<name>.felder` über `TypeCaster::fromName()`.

### `FileDriver` — `src/Driver/FileDriver.php` 🧱 P4

**Aufgabe:** eine Datei pro Ressource (CSV, JSON oder XML) als Speicher, gelesen und geschrieben über dieselben Codecs wie die HTTP-Schicht. Gedacht für kleine Datenmengen.

**Konstruktor:** `ConnectionManager $verbindungen`, `string $verbindung`, `string $ressource`, `Ressourcenconfig $config`, `Codec $codec`

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `datei` | – | `string` | Pfad: `<ordner>/<quelle>.<format>` |
| `lesen` | – | `list<Zeile>` | ganze Datei mit gemeinsamer Sperre (`flock`) lesen |
| `schreiben` | `list<Zeile> $zeilen` | `void` | exklusiv sperren, in eine Temp-Datei schreiben, per `rename()` ersetzen |
| `filtern` | `list<Zeile> $zeilen, Query $query` | `list<Zeile>` | Filter und Sortierung im Speicher |
| `naechsteId` | `list<Zeile> $zeilen` | `int` | höchste ID + 1 |

Das Schema bilden die Feldnamen aus der Kopfzeile, die Typen kommen aus der Config (sonst `string`).

### `SchemaCache` — `src/Schema/SchemaCache.php` 🧱 P2

**Aufgabe:** hält das Schema aller Ressourcen in `cache/schema.php`. Heute laufen `SHOW COLUMNS` und die Abfragen an `INFORMATION_SCHEMA` bei jedem Request. Ersetzt das `static $cache` in `spalten()`.

**Konstruktor:** `string $datei`, `int $maxAlter` (Sekunden, `0` = nie von selbst erneuern)

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `holen` | `string $schluessel, callable $lesen` | `Schema` | aus dem Cache. Fehlt der Eintrag oder ist er zu alt: `$lesen()` aufrufen (gibt ein `Schema` zurück) und speichern |
| `leeren` | – | `void` | alles verwerfen (`bin/schema-aktualisieren.php`) |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `laden` | – | `array<string, array{zeit: int, schema: Schema}>` | Cache-Datei einmal pro Request lesen (OPcache hält sie im Speicher) |
| `speichern` | `array $alles` | `void` | atomar: Temp-Datei, dann `rename()` |

Der Schlüssel ist `ConnectionManager::schluessel(<verbindung>) . '|' . <quelle>`. So bekommen gleich heißende Tabellen in verschiedenen Kundendatenbanken eigene Einträge (S3b).

---

## 10. Mapping

Namespace `Gateway\Mapping`.

### `TypeCaster` — `src/Mapping/TypeCaster.php` ✅

**Aufgabe:** erkennt aus dem SQL-Typ den `datentyp` und die Grenzen. Prüft jede Eingabe und wandelt sie um.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `fromSql` (static) | `string $sqlTyp` | `Typinfo` | z. B. `int(10) unsigned` → `{datentyp: int, min: 0, max: 4294967295}` |
| `cast` (static) | `mixed $wert, Typinfo $typ` | `Wert` | prüfen und umwandeln. Passt der Wert nicht → `InvalidArgumentException` mit deutscher Meldung ohne Feldnamen (den ergänzt der `FieldMapper`) |
| `fromName` (static) ➕ P4 | `string $datentyp, array $grenzen = []` | `Typinfo` | für MongoDB und Dateien: der Typ steht in der Config statt in der Datenbank |

| Intern (private, static) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `castInt` | `mixed $wert, Typinfo $typ` | `int` | Ziffern-Text oder Zahl im Bereich `min`–`max`. `true`/`false` → 1/0 |
| `castBool` | `mixed $wert` | `int` | `true`/`false`, `1`/`0`, `ja`/`nein` → 1/0 |
| `castFloat` | `mixed $wert, Typinfo $typ` | `float` | mit Dezimalkomma |
| `castDecimal` | `mixed $wert, Typinfo $typ` | `string` | Stellen und Nachkommastellen prüfen, bleibt Text (keine Rundung) |
| `castDateTime` | `mixed $wert, Typinfo $typ` | `string` | `Y-m-d`, `…T…`, ohne Sekunden, `TT.MM.JJJJ`. 31.02. → Fehler. Ergebnis im Datenbank-Format |
| `castString` | `mixed $wert, Typinfo $typ` | `string` | Länge (Zeichen oder Bytes), ENUM/SET in der Schreibweise der Datenbank |
| `dezimalkomma` | `string $text` | `string` | `4,2` → `4.2` |
| `wertFinden` | `string $text, list<string> $werte` | `?string` | ENUM-Wert ohne Rücksicht auf Groß-/Kleinschreibung |
| `bereich` | `Typinfo $typ` | `string` | Text für Meldungen, z. B. „von 0 bis 65535“ |

| Konstante | Typ | Inhalt |
|---|---|---|
| `GANZZAHLEN` | `array<string, array>` | Ganzzahltyp → Wertebereich mit und ohne `UNSIGNED` |
| `TEXTE` | `array<string, int>` | TEXT- und BLOB-Typ → höchste Länge in Bytes |

### `FieldMapper` — `src/Mapping/FieldMapper.php` 🧱 P2

**Aufgabe:** übersetzt zwischen API-Namen und Spalten und prüft jede Eingabe gegen das Schema. Alle Fehler einer Eingabe werden gesammelt und zusammen gemeldet.

**Konstruktor:** `Schema $schema`, `array<string, array> $feldConfig = []` (`ressourcen.<name>.felder`, ab P3)

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `eingabe` | `array<string, mixed> $daten, bool $neu` | `Zeile` | Steuerfelder entfernen, Namen angleichen (Groß-/Kleinschreibung, `name`, `aliase`). Abgelehnt werden: unbekannte, versteckte und `nurLesen`-Felder sowie Listen als Wert. Pflichtfelder (nur bei `$neu`), dann `TypeCaster::cast()`. Ergebnis mit echten Spaltennamen. Fehler → `HttpFehler` 400 „Ungültige Eingaben.“ mit `details` |
| `ausgabe` | `Zeile $zeile` | `Zeile` | Spalten → API-Namen, versteckte und `nurSchreiben`-Felder entfernen |
| `spalte` | `string $name` | `?string` | API-Name oder Alias → echte Spalte, Groß-/Kleinschreibung egal. `null` = unbekannt |
| `filterWert` | `string $spalte, mixed $wert` | `Wert` | wie `eingabe()` für einen einzelnen Filterwert. Passt nicht → `InvalidArgumentException` („Filter …“) |
| `felder` | – | `array<string, Feldinfo>` | sichtbare Felder unter ihren API-Namen (Übersicht, Hilfe, OpenAPI) |
| `pk` | – | `?string` | API-Name des Primärschlüssels (für `Location`) |
| `ohneSteuerfelder` (static) | `array<string, mixed> $daten` | `array<string, mixed>` | entfernt Felder, die mit `_` beginnen, und `operation` |

### `ReferenceChecker` — `src/Mapping/ReferenceChecker.php` 🧱 P2

**Aufgabe:** prüft Verweise beim Speichern und Löschen. Fragt dafür den Treiber der Zielressource statt direkt per SQL. Das funktioniert deshalb mit jedem Backend und ab P4 auch über Backend-Grenzen hinweg.

**Konstruktor:** `DriverFactory $treiber`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `beimSpeichern` | `string $ressource, Zeile $zeile, ?string $verbindung = null` | `void` | für jedes Feld mit Verweis: gibt es den Ziel-Eintrag (`Driver::get()`)? Sonst `HttpFehler` 400, alle Fehler gesammelt |
| `beimLoeschen` | `string $ressource, Zeile $zeile, ?string $verbindung = null` | `void` | Wird der Datensatz noch verwendet (`Driver::count()` > 0)? Dann `HttpFehler` 409 mit Ressource, Spalte und Anzahl |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `verweiseAuf` | `string $ressource, ?string $verbindung` | `list<array{ressource: string, spalte: string, ziel: string}>` | alle Felder anderer Ressourcen, die auf diese verweisen (aus `DriverFactory::schemaAlle()`) |

Ab S4 wird die Meldung beim Löschen für Aufrufer verallgemeinert, die die verwendende Ressource nicht sehen dürfen.

### `Record` — `src/Mapping/Record.php` 🧱 P2

**Aufgabe:** generisches Objekt für einen Datensatz, für PHP-Code, der die Klassen der API als Bibliothek nutzt (Ersatz für `api_outerlayer/`). Im Request-Ablauf selbst wird es nicht gebraucht. **Nicht `final`**, denn die Klassen aus `bin/klassen-erzeugen.php` erben davon.

**Konstruktor:** `string $ressource`, `Zeile $werte = []`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `get` | `string $feld` | `Wert` | unbekanntes Feld → `InvalidArgumentException` |
| `set` | `string $feld, Wert $wert` | `static` | verkettbar |
| `has` | `string $feld` | `bool` | |
| `ressource` | – | `string` | |
| `toArray` | – | `Zeile` | |
| `fromArray` (static) | `string $ressource, Zeile $werte` | `static` | |

---

## 11. Query

Namespace `Gateway\Query`.

### `Query` — `src/Query/Query.php` 🧱 P2

**Aufgabe:** beschreibt eine Listenabfrage unabhängig vom Backend. Werteobjekt.

| Eigenschaft (readonly) | Typ | Bedeutung |
|---|---|---|
| `filter` | `list<Bedingung>` | Werte schon geprüft und umgewandelt, Felder als echte Spalten |
| `sort` | `list<Sortierung>` | |
| `limit` | `int` | 1 bis `limitMaximum` |
| `offset` | `int` | ab 0 |
| `felder` | `?list<string>` | nur diese Felder (`?fields=`, P3). `null` = alle |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `seite` | `int $gesamt` | `Seite` | Seitenangaben für die Antwort |

### `QueryParser` — `src/Query/QueryParser.php` 🧱 P2

**Aufgabe:** macht aus den URL-Parametern eine `Query`. Ersetzt den Anfang von `liste()`.

**Konstruktor:** `int $limitStandard`, `int $limitMaximum`

| Konstante | Typ | Inhalt |
|---|---|---|
| `STEUER` | `list<string>` | `limit`, `offset`, `sort`, `fields`, `format`. Alles andere (außer Namen mit `_` am Anfang) ist ein Filter |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `parse` | `array<string, mixed> $parameter, FieldMapper $mapper` | `Query` | Steuerparameter und Filter trennen, Feldnamen über `$mapper->spalte()`, Werte über `$mapper->filterWert()`. Fehler sammeln → `HttpFehler` 400 |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `zahl` | `mixed $wert, int $min, int $max, string $name` | `int` | `limit`, `offset` prüfen |
| `sortierung` | `string $sort, FieldMapper $mapper` | `list<Sortierung>` | `Feld,-Feld` → aufsteigend, absteigend |
| `bedingung` | `string $feld, mixed $wert, FieldMapper $mapper` | `Bedingung` | `Anf*` → `like`. P3: `Feld[gt]=100` (PHP liefert `['gt' => '100']`) → `gt`, `Feld[in]=1,2,3` → Liste |

P3: Nur Felder aus `filterbar` bzw. `sortierbar` sind erlaubt, wenn die Config sie nennt.

---

## 12. Codec

Namespace `Gateway\Codec`.

### `Codec` — `src/Codec/Codec.php` (Interface) 🧱 P2

**Aufgabe:** Schnittstelle für jedes Format. Ein Codec wandelt nur Text in Zeilen und zurück. Die Werte prüft er nicht, das macht der `FieldMapper`.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `typ` (static) | – | `string` | Kurzname, auch für `?format=` |
| `verfuegbar` (static) | – | `bool` | z. B. ist `symfony/yaml` installiert? |
| `mimeTypes` | – | `list<string>` | der erste ist der `Content-Type` der Antwort |
| `liest` | – | `bool` | als Eingabe nutzbar? (SQL: nein) |
| `schreibt` | – | `bool` | als Ausgabe nutzbar? (Formular: nein) |
| `decode` | `string $body` | `list<array<string, mixed>>` | Text → Zeilen, Werte noch ungeprüft. Kaputter Text → `HttpFehler` 400 |
| `encodeListe` | `list<Zeile> $zeilen, Seite $seite` | `string` | eine Liste. JSON mit Hülle `{daten, gesamt, limit, offset}`, die anderen Formate nur mit den Zeilen |
| `encodeEinzeln` | `Zeile $zeile` | `string` | ein Datensatz |

Antworten, die keine Datensätze sind (Übersicht, Fehler, Löschmeldung, Anmeldung), sind immer JSON und gehen über `Response::json()`.

### `CodecRegistry` — `src/Codec/CodecRegistry.php` 🧱 P2

**Aufgabe:** wählt den Codec zum `Content-Type` und zum `Accept`-Header. Ersetzt die Formaterkennung in `eingabeLesen()`.

**Konstruktor:** `?PluginFinder $finder`, `list<string> $abschalten = []`, `array<string, class-string<Codec>> $ersetzen = []`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `fuerEingabe` | `string $contentType, string $body` | `Codec` | passender Codec. Ohne `Content-Type` und mit `{` am Anfang → JSON (wie heute). Keiner passt → `HttpFehler` 415 |
| `fuerAusgabe` | `list<string> $akzeptiert` | `Codec` | der erste passende aus `Request::akzeptiert()`. `*/*` oder nichts → JSON. Keiner passt → `HttpFehler` 406 |
| `alle` | – | `array<string, Codec>` | alle verfügbaren Codecs (für `_hilfe/formate`) |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `codecs` | – | `array<string, class-string<Codec>>` | einmal vom `PluginFinder`, danach `abschalten` und `ersetzen` angewendet |

### Codec-Bausteine

| Datei | Status | `typ()` | MIME | liest | schreibt | Abhängigkeit | Besonderheiten und interne Methoden |
|---|---|---|---|---|---|---|---|
| `JsonCodec.php` | 🧱 P2 | `json` | `application/json` | ✅ | ✅ | – | `decode`: Objekt → eine Zeile, P3 auch eine Liste von Objekten, sonst 400. `encode…`: ohne `\u`-Umlaute, `decimal` als Text |
| `FormCodec.php` | 🧱 P2 | `formular` | `application/x-www-form-urlencoded`, `multipart/form-data` | ✅ | – | – | `decode`: `parse_str()` → eine Zeile. `multipart` hat der `Request` schon in Text verwandelt |
| `CsvCodec.php` | 🧱 P3 | `csv` | `text/csv` | ✅ | ✅ | – | `trennzeichen(string $kopfzeile): string` (`;`, `,`, Tab), `ohneBom(string $text): string`, `maskieren(string $zelle): string` (`=`, `+`, `-`, `@` am Anfang → `'` davor, gegen CSV-Injection). Leere Zelle → `null`. Ausgabe mit `;` und BOM für deutsches Excel |
| `TsvCodec.php` | ➕ P3 | `tsv` | `text/tab-separated-values` | ✅ | ✅ | – | wie CSV mit Tabulator |
| `XmlCodec.php` | ➕ P3 | `xml` | `application/xml` | ✅ | ✅ | `ext-dom` | `<datensaetze><datensatz><Feld>…`, nur Elemente. Leeres Element → `null`. Externe Entities aus (`LIBXML_NONET`, nie `LIBXML_NOENT`) |
| `SqlCodec.php` | ➕ P3 | `sql` | `application/sql` | – | ✅ | – | `INSERT`-Statements. Braucht den Tabellennamen: `fuerQuelle(string $quelle): self` vor dem Kodieren |
| `YamlCodec.php` | ➕ P4 | `yaml` | `application/x-yaml` | ✅ | ✅ | `symfony/yaml` | |
| `XlsxCodec.php` | ➕ P4 | `xlsx` | `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` | ✅ | ✅ | `phpoffice/phpspreadsheet` | eigenes Größenlimit (`maxAnfrageBytesProFormat`) |

Die Text-Ausgabe der Hilfe ist kein Codec, die übernimmt der `TextRenderer`.

---

## 13. Help

Namespace `Gateway\Help`. Alles in **P3**.

### `HelpController` — `src/Help/HelpController.php` 🧱 P3

**Aufgabe:** beantwortet `_hilfe`, `_hilfe/<ressource>`, `_hilfe/filter|formate|fehler` und `?_hilfe`. Setzt `Controller` um.

**Konstruktor:** `HelpBuilder $builder`, `TextRenderer $text`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | Thema aus der Route. Bei `?format=text` oder `Accept: text/plain` als Text, sonst JSON |

### `HelpBuilder` — `src/Help/HelpBuilder.php` 🧱 P3

**Aufgabe:** baut den Inhalt der Hilfe aus Schema, Config und Kontext. Bei aktiver Sicherheit zeigt sie nur, was die Rolle darf (S4).

**Konstruktor:** `DriverFactory $treiber`, `CodecRegistry $codecs`, `array<string, Ressourcenconfig> $ressourcen`, `string $basisUrl`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `gesamt` | `Kontext $kontext` | `Hilfe` | alle Ressourcen und Befehle |
| `ressource` | `string $ressource, Kontext $kontext` | `Hilfe` | Felder, Typen, Grenzen, erlaubte Aktionen, Beispiele |
| `filter` | – | `Hilfe` | Filter, Sortierung, Seiten |
| `formate` | – | `Hilfe` | gefundene und fehlende Codecs |
| `fehler` | – | `Hilfe` | alle Statuscodes mit Bedeutung |
| `link` | `string $thema` | `string` | URL für den `hilfe`-Eintrag in Fehlermeldungen (vom `ErrorHandler` genutzt) |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `beispiele` | `string $ressource, array<string, Feldinfo> $felder` | `list<string>` | `curl`- und JSON-Beispiele aus den echten Feldern |
| `sichtbar` | `string $ressource, Kontext $kontext` | `bool` | S4: darf die Rolle die Ressource sehen? |

### `TextRenderer` — `src/Help/TextRenderer.php` 🧱 P3

**Aufgabe:** macht aus einer `Hilfe` lesbaren Text (`text/plain`). Wird auch von `bin/` für `--hilfe` genutzt.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `render` | `Hilfe $hilfe` | `string` | Titel, Abschnitte, Tabellen, Beispiele |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `tabelle` | `list<array<string, string>> $zeilen` | `string` | Spalten ausrichten (`mb_strwidth()` wegen der Umlaute) |
| `umbrechen` | `string $text, int $breite = 78` | `string` | Fließtext umbrechen |

### `OpenApiBuilder` — `src/Help/OpenApiBuilder.php` ➕ P3

**Aufgabe:** erzeugt die OpenAPI-3.0.3-Beschreibung aus dem Schema, damit `docs.html` immer zur Datenbank passt.

**Konstruktor:** `DriverFactory $treiber`, `string $basisUrl`, `array $sicherheit`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `build` | `Kontext $kontext` | `array` | das OpenAPI-Dokument als Array (S4 nach Rolle gefiltert) |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `pfade` | `string $ressource, array<string, Feldinfo> $felder` | `array` | `/<ressource>` und `/<ressource>/{id}` mit allen Operationen |
| `schemaFuerFeld` | `Feldinfo $feld` | `array` | `int` → `integer` mit `minimum`/`maximum`, `decimal` → `string` mit `pattern`, `datetime` → `format: date(-time)`, `werte` → `enum`, `laenge` → `maxLength` |
| `sicherheit` | – | `array` | `securitySchemes` mit `Token`, wenn die Anmeldung aktiv ist |

---

## 14. Security

Namespace `Gateway\Security`. Ohne SecurityCore wird aus diesem Ordner nichts geladen, außer der Anmeldung, wenn sie eingeschaltet ist.

### Schon fertig ✅

#### `Token` — `src/Security/Token.php` ✅

**Aufgabe:** erzeugt und prüft Tokens im Format `mep1.<Inhalt>.<Signatur>` (Base64url, HMAC-SHA256). Hilfsklasse, kein Baustein.

| Konstante | Typ | Inhalt |
|---|---|---|
| `PRAEFIX` | `string` | `mep1.` |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `create` (static) | `array $inhalt, string $secret, int $gueltigkeit, ?int $jetzt = null` | `array{token: string, gueltigBis: int}` | setzt `exp`, signiert |
| `verify` (static) | `string $token, string $secret, ?int $jetzt = null` | `?Tokeninhalt` | Präfix, Aufbau, Signatur (`hash_equals()`), Ablauf. `null` = ungültig |

| Intern (private, static) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `signatur` | `string $daten, string $secret` | `string` | HMAC-SHA256, Base64url |
| `base64url` | `string $bytes` | `string` | Base64 ohne `+`, `/` und `=` |

#### `Login` — `src/Security/Login.php` ✅

**Aufgabe:** prüft Benutzername oder E-Mail und Passwort gegen die Login-Tabelle und findet Konten per ID. Hilfsklasse, kein Baustein.

| Konstante | Typ | Inhalt |
|---|---|---|
| `DUMMY_HASH` | `string` | bcrypt-Hash für unbekannte Konten, damit die Laufzeit nichts verrät |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `check` (static) | `PDO $pdo, array $einstellung, string $login, string $passwort` | `?Konto` | E-Mail vor Benutzername, `password_verify()`. Klartext in der Tabelle → `KlartextPasswort` |
| `find` (static) | `PDO $pdo, array $einstellung, int\|string $id` | `?Konto` | gibt es das Konto noch? (bei jedem Request) |

| Intern (private, static) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `q` | `string $name` | `string` | Name in Backticks |

**Änderung P2:** Die `PDO`-Verbindung kommt vom `ConnectionManager` (`get('login')`) statt von `loginDb()`.

#### `KlartextPasswort` — `src/Security/KlartextPasswort.php` ✅

**Aufgabe:** Ausnahme, wenn in der Login-Tabelle ein Passwort im Klartext statt als Hash steht. Wird zu 401, mit Hinweis auf `bin/passwort-hash.php` bei `debug`.
**Erbt von:** `RuntimeException`. Hat keine eigenen Methoden.

### Fundament (S1)

#### `Waechter` — `src/Security/Waechter.php` (Interface) ➕ S1

**Aufgabe:** Schnittstelle für jede Sicherheitsfunktion. Alle Wächter haben denselben Konstruktor `(array $einstellung, ConnectionManager $verbindungen)`, damit der `SecurityCore` sie ohne Sonderfälle erzeugen kann. Wer keine Datenbank braucht, ignoriert den zweiten Parameter.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `typ` (static) | – | `string` | `ip`, `kundenschluessel`, `token`, `rollen` … |
| `verfuegbar` (static) | – | `bool` | z. B. ist APCu da? |
| `braucht` (static) | – | `list<string>` | Voraussetzungen, z. B. `['identitaet']` bei `rollen` |
| `liefert` (static) | – | `list<string>` | was er bereitstellt, z. B. `['identitaet']` bei `kundenschluessel` und `token` |
| `pruefen` | `Request $request, Kontext $kontext` | `void` | bei Ablehnung `HttpFehler` 401, 403, 404 oder 429. Darf den Kontext ergänzen (Principal, Verbindung, Rechte) |

#### `SecurityCore` — `src/Security/SecurityCore.php` ➕ S1

**Aufgabe:** ermittelt die wirksamen Wächter (Variante C: global ∪ Ressource) und führt sie in der richtigen Reihenfolge aus. `OPTIONS` und `POST /_login` sind immer offen.

**Konstruktor:** `array $sicherheit`, `array<string, Ressourcenconfig> $ressourcen`, `PluginFinder $finder`, `ConnectionManager $verbindungen`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `noetig` (static) | `Config $config, ?string $ressource` | `bool` | global aktiv oder die Ressource hat eigene Wächter? Bei `false` lädt der Kernel gar keine Sicherheitsklasse |
| `pruefen` | `Request $request, Route $route` | `Kontext` | alle wirksamen Wächter ausführen, Ergebnis ist der Kontext |
| `wirksam` | `?string $ressource` | `list<string>` | Typen der Wächter für diese Ressource |
| `bestehtAuch` | `Request $request, string $ressource, Kontext $kontext` | `bool` | für die Gesamthilfe: Besteht der Aufrufer auch die Wächter dieser Ressource? Wirft nicht |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `reihenfolge` | `list<string> $typen` | `list<string>` | wer etwas liefert, kommt vor dem, der es braucht. Fehlt etwas → `ConfigFehler` |
| `waechter` | `string $typ` | `Waechter` | Instanz, einmal pro Request |

#### `Kontext` — `src/Security/Kontext.php` ➕ S1

**Aufgabe:** trägt durch den Request, wer anfragt und was er darf. Ohne SecurityCore ist er immer anonym.

| Eigenschaft | Typ | Bedeutung |
|---|---|---|
| `principal` | `Principal` | Standard: anonym |
| `ressource` | `?string` | die angefragte Ressource |
| `aktion` | `?string` | `c`, `r`, `u` oder `d` |
| `verbindung` | `?string` | Verbindung des Kunden (S3b). `null` = die der Ressource |
| `rechte` | `array<string, string>` | Ressource → Buchstaben, nach dem Rollen-Wächter (S4) |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `anonym` (static) | `?string $ressource = null, ?string $aktion = null` | `self` | Kontext ohne Identität |
| `principal` | – | `Principal` | |
| `anmelden` | `Principal $principal` | `void` | setzt die Identität, nur einmal. Ein zweiter, anderer Principal → `LogicException` |
| `verbindung` | – | `?string` | |
| `verbindungSetzen` | `string $name` | `void` | |
| `rechteSetzen` | `string $ressource, string $rechte` | `void` | |
| `darf` | `string $ressource, string $aktion` | `bool` | ohne Rollen immer `true` (die Obergrenze `aktionen` prüft der `ActionGuard`) |
| `sieht` | `string $ressource` | `bool` | Recht nicht leer (S4) |

In P2, noch ohne SecurityCore, erzeugt der Kernel den Kontext und der `TokenWaechter` trägt das Konto ein.

#### `Principal` — `src/Security/Principal.php` ➕ S1

**Aufgabe:** wer anfragt. Werteobjekt.

| Eigenschaft (readonly) | Typ | Bedeutung |
|---|---|---|
| `art` | `string` | `anonym`, `konto` oder `kunde` |
| `id` | `int\|string\|null` | `IID` aus der Login-Tabelle bzw. Kundenname |
| `name` | `string` | |
| `email` | `?string` | nur bei `konto` |
| `rolle` | `?string` | ab S4 |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `anonym` (static) | – | `self` | |
| `ausKonto` (static) | `Konto $konto` | `self` | |
| `ausKunde` (static) | `string $name, array $kunde` | `self` | mit Rolle aus der Config |
| `istAnonym` | – | `bool` | |

### Wächter-Bausteine

Alle liegen in `src/Security/`, enden auf `…Waechter.php` und setzen `Waechter` um.

| Datei | Status | `typ()` | braucht | liefert | Einstellung | `pruefen()` | Ablehnung |
|---|---|---|---|---|---|---|---|
| `TokenWaechter.php` | ➕ P2 (aus `angemeldetesKonto()`), ab S1 Baustein | `token` | – | `identitaet` | `header`, `token`, `login` | Header lesen, Präfix abschneiden (Groß-/Kleinschreibung egal), `Token::verify()`, Konto per `Login::find()` (S5: Kunde aus der Config), `Kontext::anmelden()` | 401 mit Hinweis auf `POST /_login` |
| `KundenschluesselWaechter.php` | ➕ S3 | `kundenschluessel` | – | `identitaet` | `header`, `kunden`, `token.nurToken` | SHA-256 des Schlüssels mit `hash_equals()` gegen **alle** Kunden (gleiche Laufzeit), `aktiv` prüfen, Principal mit Rolle, Verbindung setzen (S3b) | 401 |
| `RollenWaechter.php` | ➕ S4 | `rollen` | `identitaet` | – | `rollen` | Recht = Rolle ∩ `aktionen`. Rechte aller Ressourcen in den Kontext (für den Hilfe-Filter) | leer → 404, Aktion fehlt → 403 |
| `IpWaechter.php` | ➕ S2 | `ip` | – | – | `ip.erlaubt`, `ip.vertrauenswuerdigeProxys` | Client-IP gegen die erlaubten Netze | 403 |
| `HttpsWaechter.php` | ➕ S2 | `https` | – | – | – | `Request::https`, `X-Forwarded-Proto` nur von vertrauenswürdigen Proxys | 403 |
| `NurLesenWaechter.php` | ➕ S2 | `nurLesen` | – | – | – | alles außer `GET`, `HEAD`, `OPTIONS` ablehnen | 403 |
| `RequestLimitWaechter.php` | ➕ S6 | `requestLimit` | – (optional `identitaet`) | – | `requestLimit.proMinute`, `requestLimit.je` | Zähler pro Minute in APCu, je Kunde oder IP | 429 mit `Retry-After` |
| `AuditWaechter.php` | ➕ S6 | `audit` | – (sinnvoll mit `identitaet`) | – | `audit.ziel`, `audit.pfad` | merkt sich Schreibzugriffe und protokolliert nach erfolgreicher Antwort Kunde, Zeit, Ressource, ID und Aktion | – |

Interne Methoden der Wächter:

| Wächter | Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|---|
| `TokenWaechter` | `tokenLesen` | `Request $request` | `string` | Token aus dem Header, ohne Präfix. `''` = keiner |
| `KundenschluesselWaechter` | `kundeFinden` | `string $schluessel` | `?array{name: string, kunde: array}` | passender, aktiver Kunde |
| `RollenWaechter` | `recht` (static) | `array $rollen, string $rolle, string $ressource, string $aktionen` | `string` | `(rollen[rolle][ressource] ?? rollen[rolle]['*'] ?? '') ∩ aktionen` |
| `IpWaechter` | `clientIp` | `Request $request` | `string` | `X-Forwarded-For` nur, wenn die Anfrage von einem vertrauenswürdigen Proxy kommt |
| `IpWaechter` | `imNetz` | `string $ip, string $netz` | `bool` | IPv4 und IPv6, mit CIDR (`192.168.0.0/16`) |
| `RequestLimitWaechter` | `zaehlerSchluessel` | `Kontext $kontext, Request $request` | `string` | Kundenname oder IP + aktuelle Minute |

---

## 15. Cli und `bin/`

### `Konsole` — `src/Cli/Konsole.php` ➕ P4

**Aufgabe:** gemeinsame Helfer für alle Werkzeuge in `bin/`, z. B. damit jedes `--hilfe` gleich aussieht. Alle Methoden sind statisch.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `nurKommandozeile` | – | `void` | Aufruf über das Web → 404 und Ende |
| `hilfeGewuenscht` | `list<string> $argv` | `bool` | `--hilfe`, `--help` oder `-h` |
| `optionen` | `list<string> $argv` | `array<string, string\|bool>` | `--nach=archiv` → `['nach' => 'archiv']`, `--probelauf` → `true` |
| `argumente` | `list<string> $argv` | `list<string>` | alles ohne `--` |
| `ausgeben` | `string $text` | `void` | nach STDOUT |
| `fehler` | `string $meldung, int $code = 1` | `never` | nach STDERR, dann Ende mit Exit-Code |
| `verdecktLesen` | `string $frage` | `string` | Eingabe ohne Anzeige (`stty`), Frage nach STDERR (heute in `passwort-hash.php`) |

### Werkzeuge

| Datei | Status | Aufruf | Aufgabe | nutzt | Exit-Code |
|---|---|---|---|---|---|
| `bin/passwort-hash.php` | ✅ (P4: nutzt `Konsole`) | `php bin/passwort-hash.php` | fragt ein Passwort verdeckt ab und gibt den Hash für die Login-Tabelle aus | `password_hash()` | 0, bei leerer oder abweichender Eingabe 1 |
| `bin/hilfe.php` | 🧱 P4 | `php bin/hilfe.php` | listet alle Werkzeuge mit einer Zeile Beschreibung | `Konsole`, `TextRenderer` | 0 |
| `bin/config-pruefen.php` | 🧱 P4 | `php bin/config-pruefen.php [--verbindungen]` | Config laden und prüfen, Bausteine prüfen (`PluginFinder::pruefen()`). Mit `--verbindungen` jede Verbindung testweise aufbauen. Warnt, wenn der SecurityCore aus ist und die API nicht nur auf localhost läuft | `ConfigLoader`, `ConfigValidator`, `PluginFinder`, `ConnectionManager` | 0 = in Ordnung, 1 = Fehler |
| `bin/schema-aktualisieren.php` | 🧱 P2 | `php bin/schema-aktualisieren.php` | `SchemaCache::leeren()`, dann das Schema aller Ressourcen neu lesen. Gibt Ressource und Anzahl der Felder aus | `SchemaCache`, `DriverFactory` | 0, bei Datenbankfehler 1 |
| `bin/bausteine-aktualisieren.php` | 🧱 P4 (umbenennen, siehe Abschnitt 17) | `php bin/bausteine-aktualisieren.php` | `PluginFinder::neuSuchen()` für Connector, Codec und Waechter. Zeigt gefundene und fehlende Bausteine, weist bei OPcache auf den Neustart hin | `PluginFinder` | 0 |
| `bin/schluessel-erzeugen.php` | ➕ S3 | `php bin/schluessel-erzeugen.php <kunde>` | 32 Byte Zufall als Hex, **einmal** anzeigen, dazu die `.env`-Zeile `KEY_<KUNDE>_HASH=<sha256>` und die Zeile für `kunden` in der Config | `Konsole` | 0, ohne Kundennamen 1 |
| `bin/klassen-erzeugen.php` | 🧱 P4 | `php bin/klassen-erzeugen.php [--probelauf]` | pro Ressource eine Klasse, die von `Record` erbt, mit typisierten Gettern und Settern, nach `src/Model/` | `DriverFactory`, `Record` | 0 |
| `bin/umziehen.php` | 🧱 P4 | `php bin/umziehen.php <ressource> --nach=<verbindung> [--probelauf]` | liest seitenweise über den Quell-Treiber und schreibt über den Ziel-Treiber. Prüft vorher, ob die Felder passen | `DriverFactory`, `Query` | 0, bei Fehler 1 |

---

## 16. Sonstige Dateien und Tests

| Datei | Aufgabe | Status und Änderungen |
|---|---|---|
| `config/gateway.php` | Config als PHP-Array, bekommt `$env` | ✅. P2: `bausteine`, P3: `aktionen`, `felder`, `beschreibung`, `verweise`, S1: `sicherheit.waechter` |
| `config/.env.example` | Vorlage für `config/.env` | ✅ |
| `config/.htaccess` | `Require all denied` | ✅ |
| `.htaccess` | Rewrite, `Authorization` an PHP, interne Ordner sperren | ✅ |
| `cache/schema.php` | erzeugt vom `SchemaCache`, nicht im Git | P2 |
| `cache/bausteine-<md5>.php` | erzeugt vom `PluginFinder`, nicht im Git | P2 |
| `client/index.php` | Test-Client im Browser | ✅, bleibt unverändert nutzbar |
| `docs.html` | Swagger UI | ✅. P3: lädt `api.php/_openapi` statt `openapi.yaml` |
| `openapi.yaml` | handgeschriebene API-Beschreibung | ✅. P3: entfällt |
| `login.sql` | Vorlage für die Login-Tabelle | ✅ |
| `composer.json` | PSR-4-Autoloading | ✅. P3/P4: `suggest` für `symfony/yaml` und `phpoffice/phpspreadsheet`, `require-dev` für `phpunit/phpunit` |
| `Aufgabe.md` | ursprüngliche Aufgabenstellung | bleibt |
| `api_outerlayer/DataSource.php` | erster Entwurf einer Datenquelle | P2: löschen, die Idee steckt jetzt in `Driver` |

### Tests — `tests/` ➕

Mit PHPUnit, je eine Testklasse pro Klasse. Tests brauchen keinen Webserver, weil `Request` und `Response` keine Superglobals mehr anfassen.

| Testklasse | prüft | Hinweis |
|---|---|---|
| `TypeCasterTest` | alle Typen, Grenzen, Dezimalkomma, Datumsformate, Fehlermeldungen | sofort möglich ✅ |
| `TokenTest` | Erzeugen, Prüfen, manipuliert, abgelaufen, falsches Secret | sofort möglich ✅ |
| `ConfigValidatorTest` | jede Regel mit einer passenden falschen Config | sofort möglich ✅ |
| `RouterTest`, `RequestTest` | Pfade, Override, Header, Größenlimit | P2 |
| `QueryParserTest`, `FieldMapperTest` | Filter, Sortierung, Namen, Pflichtfelder, Sammeln der Fehler | P2, mit festem Schema-Array |
| `ConnectionManagerTest` | lazy, eine Verbindung pro Name, 503 | P2, mit SQLite im Speicher über `ersetzen` |
| `PdoDriverTest` | CRUD, Verweise, Fehlerübersetzung | P2, gegen eine Test-Datenbank in MariaDB (SQLite erst, wenn der `PdoDriver` es kann) |
| `JsonCodecTest`, `CsvCodecTest` | Ein- und Ausgabe, BOM, Trennzeichen, CSV-Injection | P2 / P3 |
| `PluginFinderTest` | Suche, Cache, doppelte Typen, ungültige Dateien | P2, mit einem Temp-Ordner |
| `SecurityCoreTest` | Variante C, Reihenfolge, fail closed | S1 |

---

## 17. Was am Gerüst zu ändern ist

| Datei | Problem | Änderung | Wann |
|---|---|---|---|
| `src/Http/Controller.php` | UTF-8-BOM, kein `<?php`, Tippfehler `Contoller` | nach `src/Http/Controller/Controller.php` verschieben, so wie `Connector/Connector.php`, `Codec/Codec.php` und `Driver/Driver.php` | P2 |
| `api_outerlayer/DataSource.php` | UTF-8-BOM, kein `<?php` | löschen, ersetzt durch `Driver` | P2 |
| `bin/baustein-aktualisieren.php` | heißt im README und HANDBUCH `bausteine-aktualisieren.php` | umbenennen | P4 |
| leere Gerüst-Dateien | PHP lädt sie ohne Fehler, aber die Klasse fehlt dann | erst füllen, wenn ihr Schritt dran ist. Der `PluginFinder` überspringt leere Dateien (`class_exists()` ist `false`) | – |

**Fehlende Dateien**, anzulegen in ihrem Schritt:

| Phase | Dateien |
|---|---|
| P2 | `src/Http/Route.php`, `src/Http/HttpFehler.php`, `src/Http/Controller/ResourceController.php`, `OverviewController.php`, `LoginController.php`, `src/Config/ConfigFehler.php`, `src/Security/TokenWaechter.php` |
| P3 | `src/Http/Controller/OpenApiController.php`, `src/Help/OpenApiBuilder.php`, `src/Codec/TsvCodec.php`, `XmlCodec.php`, `SqlCodec.php` |
| P4 | `src/Http/Controller/ConvertController.php`, `src/Cli/Konsole.php`, `src/Codec/YamlCodec.php`, `XlsxCodec.php` |
| S1–S6 | `src/Security/Waechter.php`, `SecurityCore.php`, `Kontext.php`, `Principal.php` und die Wächter-Bausteine, `bin/schluessel-erzeugen.php` |
| laufend | `tests/` |

---

## 18. Festgelegt in diesem Plan

Diese Punkte präzisieren die Skizzen im README. Das README ist darauf angepasst.

| Punkt | Festlegung | Grund |
|---|---|---|
| Codec-Ausgabe | `encodeListe()` und `encodeEinzeln()` statt eines `encode()` | JSON braucht bei Listen die Hülle `{daten, gesamt, …}` und bei einem Datensatz ein einzelnes Objekt. CSV und XML geben nur Zeilen aus |
| Codec-Richtung | `liest()` und `schreibt()` im Interface | Formular gibt es nur als Eingabe, SQL nur als Ausgabe. 415 und 406 lassen sich so richtig unterscheiden |
| `multipart/form-data` | der `Request` baut den Body aus `$_POST` nach | PHP lässt `php://input` bei multipart leer. So bekommt jeder Codec nur Text |
| Ausnahmen | deutsche Namen: `HttpFehler`, `ConfigFehler` (statt `ConfigException` aus der README-Skizze) | einheitlich mit `VerbindungFehlgeschlagen` und `KlartextPasswort` |
| Controller | Interface und Controller in `src/Http/Controller/` | gleiches Muster wie die anderen Ordner, kein Namespace, der wie eine Klasse heißt |
| `ConnectionManager` | `?PluginFinder $finder`, `null` = nur die Liste `ersetzen` | Schritt 1 von P2 kommt ohne `PluginFinder` aus, Tests hängen nicht vom Dateisystem ab |
| `ConnectionManager::schluessel()` | eindeutiger Name je Verbindung, ohne Passwort | Schema-Cache und eigene Datenbank pro Kunde (S3b) brauchen ihn |
| Treiber | ein Treiber gehört zu **einer** Ressource (`DriverFactory::fuer()`) | Methoden brauchen keinen Tabellennamen als Parameter |
| `Driver::faehigkeiten()` | übernimmt `capabilities()` aus `DataSource.php` | Listen anlegen (alle oder keiner) geht nur mit Transaktionen |
| Login in der Wächter-Welt | Wächter `login` = `LoginController` + `Login` (nur bei `POST /_login`). Wächter `token` = `TokenWaechter` (bei jedem Request) | Das Passwort wird nur einmal geprüft, der Token bei jeder Anfrage |
| Wächter-Konstruktor | einheitlich `(array $einstellung, ConnectionManager $verbindungen)` | der `SecurityCore` erzeugt alle gleich |

---

## 19. Reihenfolge der Umsetzung (Phase 2)

Jeder Schritt ist ein eigener PR. `api.php` läuft nach jedem Schritt weiter, `client/index.php` und `docs.html` sind der Test.

| Schritt | Neue bzw. gefüllte Klassen | In `api.php` fällt weg |
|---|---|---|
| 1 | `ConnectionManager`, `PdoConnector`, `Connector`, `VerbindungFehlgeschlagen`, `ConfigFehler` | `db()` und `loginDb()` holen ihre Verbindung beim `ConnectionManager`. 503 statt 500, wenn die Datenbank fehlt |
| 2 | mehrere Verbindungen | Regel „eine Verbindung für alle Ressourcen“ im `ConfigValidator` |
| 3 | `HttpFehler`, `Response`, `ErrorHandler`, `Request`, `Router`, `Route` | `antwort()`, `fehler()`, `exceptionBehandeln()`, `headerLesen()`, Abschnitt 6b und 6c |
| 4 | `Driver`, `DriverFactory`, `PdoDriver`, `SchemaCache`, `Query`, `QueryParser`, `bin/schema-aktualisieren.php` | `spalten()`, `primaerschluessel*()`, `bezeichner()`, `holen()`, `liste()`, `anlegen()`, `aendern()`, `loeschen()`, `MYSQL_FEHLER` |
| 5 | `FieldMapper`, `ReferenceChecker` | `spalteFinden()`, `namenAngleichen()`, `felderPruefen()`, `ohneSteuerfelder()`, `verwendungPruefen()` |
| 6 | `PluginFinder` | – (der `ConnectionManager` bekommt den Finder) |
| 7 | `Codec`, `CodecRegistry`, `JsonCodec`, `FormCodec` | `eingabeLesen()` |
| 8 | `Kernel`, `Controller`, `ResourceController`, `OverviewController`, `LoginController`, `TokenWaechter` | Rest von Abschnitt 6, `anmelden()`, `angemeldetesKonto()`. `api.php` startet nur noch den Kernel |

P3, P4 und S1–S6 folgen der [Roadmap im README](README.md#roadmap). Welche Dateien dazugehören, steht in [Abschnitt 17](#17-was-am-gerüst-zu-ändern-ist).

---

## 20. Offene Entscheidungen

Jeweils mit Empfehlung. Zu entscheiden spätestens in der genannten Phase.

| Frage | Empfehlung | Wann |
|---|---|---|
| Treiber fest in der `DriverFactory` oder als Baustein über den `PluginFinder`? | **fest.** Es gibt nur drei Treiber, und ein neues Backend braucht ohnehin Connector **und** Treiber. Später ist `Driver::typ()` + `PluginFinder` nachrüstbar | P2 |
| Wie protokolliert `audit` erst **nach** dem erfolgreichen Schreiben? Wächter prüfen vorher | zweites, optionales Interface `NachDerAntwort` mit `danach(Request $request, Kontext $kontext, Response $antwort): void`, das der Kernel nach Schritt 11 aufruft | S6 |
| Wohin schreibt `bin/klassen-erzeugen.php`? | `src/Model/` (Namespace `Gateway\Model`), mit Kopfkommentar „erzeugt, nicht von Hand ändern“ | P4 |
| Tests mit PHPUnit über Composer? | **ja**, als `require-dev`. Für den Betrieb in XAMPP bleibt Composer unnötig | ab P2 |

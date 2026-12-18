# MyEndPoint – Klassenplan

Dieser Plan beschreibt **jede Datei und jede Klasse** der Version 2.0: Aufgabe, Funktionsnamen, Parameter, Rückgabe- und Wertetypen. Er enthält **keinen fertigen Code**.

Unter den Tabellen jeder Klasse steht eine Erklärung in zwei Teilen:
- **Welche Werte sie verwendet:** welche Typen hinein- und herausgehen, und warum gerade diese.
- **Was die Funktionen machen:** jede Funktion Schritt für Schritt, mit Beispielwerten aus `fahrzeugverwaltung` und den echten Meldungen.

Wie man das in PHP schreibt, wird beim jeweiligen Schritt der [Roadmap](README.md#roadmap) entschieden. Wer zuerst das Ganze verstehen will, liest [Die Typen im Einzelnen](#die-typen-im-einzelnen) und [Der Weg eines Datensatzes](#der-weg-eines-datensatzes).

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
20. [Entscheidungen](#20-entscheidungen)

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
| `Config` | `array` | Rückgabe von `config/gateway.php`: `debug`, `grenzen`, `cors`, `verbindungen`, `ressourcen`, `sicherheit`, `bausteine` ✅ |
| `Verbindungsconfig` | `array{treiber: string, dsn?: string, user?: string, pass?: string, uri?: string, datenbank?: string, ordner?: string, format?: string}` | ein Eintrag aus `verbindungen` |
| `Ressourcenconfig` | `array{verbindung: string, quelle: string, beschreibung?: string, aktionen?: string, felder?: array, verweise?: array<string, string>, sicherheit?: list<string>, filterbar?: list<string>, sortierbar?: list<string>}` | ein Eintrag aus `ressourcen` |
| `Konto` | `array{id: int\|string, name: string, email: string}` | ein Konto aus der Login-Tabelle ✅ |
| `Tokeninhalt` | `array{k: int\|string, n: string, exp: int}` | Inhalt eines Tokens ✅ (Konto-ID, Name, Ablauf als Unix-Zeit) |
| `Hilfe` | `array{titel: string, beschreibung: ?string, abschnitte: list<array{titel: string, text?: string, tabelle?: list<array<string, string>>, beispiele?: list<string>}>}` | Inhalt eines Hilfe-Befehls (P3) |

### Warum Arrays und wann Klassen?

In Java würde man für ein Fahrzeug eine Klasse `Fahrzeug` mit den Feldern `fid`, `fahrzeugName`, `leistung` schreiben. Das geht hier nicht, weil die API **beim Programmieren nicht weiß, welche Spalten es gibt**. Sie liest sie erst zur Laufzeit aus der Datenbank. Kommt eine Spalte dazu, soll das ohne Codeänderung funktionieren. Deshalb gilt:

| Art von Wert | Umsetzung | Beispiele | Grund |
|---|---|---|---|
| **Daten** (Datensätze, Felder, Schema) | Arrays, beschrieben durch die Formen oben | `Zeile`, `Feldinfo`, `Schema` | Die Felder kommen aus der Datenbank, nicht aus dem Code. Eine Map passt sich jeder Tabelle an |
| **Steuerung** (Anfrage, Route, Abfrage, wer fragt) | Klassen mit festen, typisierten Eigenschaften | `Request`, `Route`, `Query`, `Kontext`, `Principal`, `Response` | Ihre Felder stehen fest. PHP prüft die Typen, die IDE kennt die Namen |

Die Array-Formen haben deshalb **feste Schlüssel, aber offene Inhalte**: Eine `Zeile` hat immer Text-Schlüssel und einfache Werte, welche Schlüssel es sind, bestimmt die Tabelle.

### Die Typen im Einzelnen

**`Wert`**: der Inhalt eines einzelnen Feldes, die kleinste Einheit. Beispiele: `110`, `"Golf"`, `"12.50"`, `"2026-12-24"`, `null`.
- `bool` kommt als `1`/`0` vor, weil MySQL kein echtes Ja/Nein kennt (`TINYINT(1)`). So sehen Ja/Nein-Felder in JSON, CSV und XML gleich aus.
- `decimal` bleibt Text (`"12.50"`), weil eine Kommazahl (`float`) manche Werte nicht genau speichern kann (`0.1 + 0.2` ergibt `0.30000000000000004`). Bei Preisen darf nichts gerundet werden.
- Datum und Uhrzeit sind Text im Datenbank-Format (`"2026-12-24 18:30:00"`), kein `DateTime`-Objekt. Jedes Format kann Text direkt weitergeben.
- Listen und Objekte sind **keine** Werte. Damit passt jede Zeile auch in eine CSV-Datei.

**`Zeile`**: ein Datensatz als Map von Feldname zu `Wert`, in Java `Map<String, Object>`.

```text
['FID' => 43, 'Fahrzeug_Name' => 'Golf', 'Leistung' => 110, 'FTID' => 3, 'FAID' => 1, 'TID' => 2, 'FHID' => 7]
```

Es gibt zwei Namenswelten: Im Treiber heißen die Schlüssel wie die **Spalten der Tabelle**, beim Client wie die **Felder der API**. Heute sind beide gleich. Ab P3 kann die Config ein Feld umbenennen (`'Fahrzeug_Name' => ['name' => 'name']`). Übersetzt wird nur im `FieldMapper`, alle anderen Klassen sehen immer nur eine der beiden Welten.

**`Typinfo`**: was der `TypeCaster` aus dem Spaltentyp der Datenbank herausliest. Pflicht ist nur `datentyp`, die anderen Schlüssel kommen nur vor, wenn sie zum Typ passen (daher das `?` in der Form):

| Spaltentyp in MariaDB | `Typinfo` |
|---|---|
| `int(11)` | `['datentyp' => 'int', 'min' => -2147483648, 'max' => 2147483647]` |
| `smallint(5) unsigned` | `['datentyp' => 'int', 'min' => 0, 'max' => 65535]` |
| `tinyint(1)` | `['datentyp' => 'bool']` |
| `decimal(6,2)` | `['datentyp' => 'decimal', 'stellen' => 6, 'nachkomma' => 2]` → höchstens `9999.99` |
| `varchar(50)` | `['datentyp' => 'string', 'laenge' => 50]` → 50 **Zeichen** |
| `text` | `['datentyp' => 'string', 'laenge' => 65535, 'bytes' => true]` → 65535 **Bytes** (ein `ä` sind 2 Bytes) |
| `enum('PKW','LKW')` | `['datentyp' => 'string', 'werte' => ['PKW', 'LKW']]` |
| `set('Klima','Navi')` | `['datentyp' => 'string', 'werte' => ['Klima', 'Navi'], 'mehrfach' => true]` → `"Klima,Navi"` erlaubt |
| `date` | `['datentyp' => 'datetime', 'format' => 'Y-m-d']` |
| `datetime`, `timestamp` | `['datentyp' => 'datetime', 'format' => 'Y-m-d H:i:s']` |
| `time` | `['datentyp' => 'string', 'format' => 'H:i:s']` |
| unbekannt, z. B. `geometry` | `['datentyp' => 'string']` → keine Prüfung, das übernimmt die Datenbank |

**`Feldinfo`**: alles über ein Feld, also die `Typinfo` plus die Eigenschaften der Spalte. So steht ein Feld heute in der Übersicht `GET api.php`:

```text
'FTID' => ['typ' => 'int(11)', 'datentyp' => 'int', 'min' => -2147483648, 'max' => 2147483647,
           'pk' => false, 'auto' => false, 'null' => false, 'pflicht' => true,
           'verweis' => ['ressource' => 'fahrzeugtypen', 'spalte' => 'FTID']]
```

| Schlüssel | Typ | Bedeutung | Woher |
|---|---|---|---|
| `typ` | `string` | der Typ, wie die Datenbank ihn meldet | `SHOW COLUMNS`, Spalte `Type` |
| `pk` | `bool` | gehört zum Primärschlüssel | `Key = 'PRI'` |
| `auto` | `bool` | die Datenbank vergibt den Wert selbst (`AUTO_INCREMENT`) | `Extra` |
| `null` | `bool` | darf leer (`NULL`) sein | `Null = 'YES'` |
| `pflicht` | `bool` | muss beim Anlegen kommen: nicht `NULL`, kein Standardwert, nicht automatisch | aus den drei Angaben davor berechnet |
| `verweis` | `?Verweis` | zeigt auf eine andere Ressource, sonst `null` | Fremdschlüssel oder Namensregel |

**`Verweis`**: wohin ein Feld zeigt. `['ressource' => 'fahrzeugtypen', 'spalte' => 'FTID']` heißt: Der Wert in `fahrzeuge.FTID` muss in der Spalte `FTID` der Ressource `fahrzeugtypen` vorkommen. Darin steht die **Ressource**, nicht die Tabelle, weil der Client nur Ressourcen kennt (`GET api.php/fahrzeugtypen/3`).

**`Schema`**: alle Felder einer Ressource plus der Primärschlüssel.

```text
['quelle' => 'fahrzeuge', 'pk' => 'FID', 'beschreibung' => null,
 'felder' => ['FID' => Feldinfo, 'Fahrzeug_Name' => Feldinfo, 'Leistung' => Feldinfo, 'FTID' => Feldinfo, …]]
```

`pk` ist `null`, wenn die Tabelle keinen oder einen zusammengesetzten Primärschlüssel hat. Dann gibt es keinen Zugriff per ID, nur die Liste. Das Schema entsteht in `Driver::schema()`, wird im `SchemaCache` gespeichert und vom `FieldMapper`, `ReferenceChecker`, der Übersicht, der Hilfe und der OpenAPI-Beschreibung gelesen.

**`Ergebnisliste`** und **`Seite`**: was eine Liste zurückgibt. Der Treiber liefert die Zeilen und die Gesamtzahl, `Query::seite()` macht daraus die Seitenangaben für die Antwort.

```text
Ergebnisliste:  ['daten' => [Zeile, Zeile], 'gesamt' => 5]
Seite:          ['gesamt' => 5, 'limit' => 2, 'offset' => 0]
```

`gesamt` zählt **alle** Treffer, ohne `limit`. Daran sieht der Client, ob es weitere Seiten gibt.

**`Bedingung`**: ein Filter, so dass jeder Treiber ihn versteht. Feld und Wert sind schon geprüft, der Treiber übersetzt nur noch `op` in seine Sprache.

| Anfrage | `Bedingung` | MariaDB macht daraus |
|---|---|---|
| `?Leistung=110` | `['feld' => 'Leistung', 'op' => 'eq', 'wert' => 110]` (Zahl, schon umgewandelt) | `` `Leistung` = ? `` mit `110` |
| `?Fahrzeug_Name=VW*` | `['feld' => 'Fahrzeug_Name', 'op' => 'like', 'wert' => 'VW*']` | `` `Fahrzeug_Name` LIKE ? `` mit `VW%` |
| 🔜 `?Leistung[gt]=100` | `['feld' => 'Leistung', 'op' => 'gt', 'wert' => 100]` | `` `Leistung` > ? `` |
| 🔜 `?FTID[in]=1,3` | `['feld' => 'FTID', 'op' => 'in', 'wert' => [1, 3]]` | `` `FTID` IN (?, ?) `` |

Der Stern bleibt im Wert stehen. Erst der Treiber macht daraus das Platzhalterzeichen seines Backends (`%` in SQL, `.*` in MongoDB).

**`Sortierung`**: `?sort=-Leistung,Fahrzeug_Name` wird zu `[['feld' => 'Leistung', 'absteigend' => true], ['feld' => 'Fahrzeug_Name', 'absteigend' => false]]`. Das Minus heißt absteigend.

**`Config`, `Verbindungsconfig`, `Ressourcenconfig`**: das, was `config/gateway.php` zurückgibt. Es wird einmal pro Request geladen und danach nur gelesen, nie geändert.

```text
Verbindungsconfig:  ['treiber' => 'pdo', 'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=fahrzeugverwaltung;charset=utf8mb4',
                     'user' => 'root', 'pass' => '']
Ressourcenconfig:   ['verbindung' => 'fahrzeuge', 'quelle' => 'fahrzeuge']
```

Welche Schlüssel eine Verbindung braucht, hängt vom `treiber` ab: `pdo` braucht `dsn`, `user` und `pass`, `mongo` braucht `uri` und `datenbank`, `datei` braucht `ordner` und `format`.

**`Konto`** und **`Tokeninhalt`**: wer angemeldet ist.

```text
Konto:        ['id' => 1, 'name' => 'admin', 'email' => 'admin@test.com']       ← nie mit Passwort-Hash
Tokeninhalt:  ['k' => 1, 'n' => 'admin', 'exp' => 1796400000]                     ← k = Konto-ID, n = Name, exp = Ablauf
```

Die Schlüssel im Token sind absichtlich kurz, weil der Token bei jeder Anfrage mitgeschickt wird. `exp` ist eine Unix-Zeit: Sekunden seit dem 01.01.1970.

**`Hilfe`**: der Inhalt eines Hilfe-Befehls, unabhängig von der Ausgabe. Der `HelpController` gibt ihn als JSON aus, der `TextRenderer` als Text.

```text
['titel' => 'Ressource fahrzeuge', 'beschreibung' => 'Alle Fahrzeuge …',
 'abschnitte' => [['titel' => 'Felder', 'tabelle' => [['Feld' => 'Leistung', 'Typ' => 'ganze Zahl 0–65535', …]]],
                  ['titel' => 'Beispiele', 'beispiele' => ['GET api.php/fahrzeuge?Leistung=110', …]]]]
```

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

### Der Weg eines Datensatzes

Drei Beispiele zeigen, welche Klasse einen Wert bekommt, was sie daraus macht und welchen Typ er danach hat. Grundlage sind die Tabellen in `fahrzeugverwaltung`.

#### Beispiel 1: Fahrzeug anlegen

```http
POST /MyEndPoint/api.php/fahrzeuge
Content-Type: application/json

{"fahrzeug_name": " Golf ", "leistung": "110", "ftid": 3, "faid": 1, "tid": 2, "fhid": 7}
```

| # | Klasse und Funktion | Ergebnis | Typ |
|---|---|---|---|
| 1 | `Request::fromGlobals()` | `methode = 'POST'`, `pfad = '/MyEndPoint/api.php/fahrzeuge'`, `body = '{"fahrzeug_name": " Golf ", …}'` | `Request`, der Body noch als Text |
| 2 | `Router::route()` | `art = 'ressource'`, `ressource = 'fahrzeuge'`, `id = null` | `Route` |
| 3 | `CodecRegistry::fuerEingabe('application/json', …)` | der `JsonCodec` | `Codec` |
| 4 | `JsonCodec::decode()` | `[['fahrzeug_name' => ' Golf ', 'leistung' => '110', 'ftid' => 3, 'faid' => 1, 'tid' => 2, 'fhid' => 7]]` | `list<array<string, mixed>>`, noch ungeprüft |
| 5 | `Request::methodeBestimmen()` | `'POST'` (kein `_method` im Body) | `string` |
| 6 | Kernel: SecurityCore aus | `Kontext::anonym('fahrzeuge', 'c')` | `Kontext` |
| 7 | `DriverFactory::fuer('fahrzeuge')` | ein `PdoDriver`. **Noch keine Datenbankverbindung** | `Driver` |
| 8 | `PdoDriver::schema()` → `SchemaCache::holen()` | das Schema aus `cache/schema.php`, ohne Abfrage an die Datenbank | `Schema` |
| 9 | `FieldMapper::eingabe($zeile, neu: true)` | `['Fahrzeug_Name' => 'Golf', 'Leistung' => 110, 'FTID' => 3, 'FAID' => 1, 'TID' => 2, 'FHID' => 7]`: Namen angeglichen, `' Golf '` getrimmt, `'110'` zur Zahl gemacht | `Zeile` |
| 10 | `ReferenceChecker::beimSpeichern()` | fragt `fahrzeugtypen`: `count(['FTID' => 3])` = 1, also in Ordnung. Ebenso `FAID`, `TID`, `FHID`. Hier öffnet der `ConnectionManager` die **erste** Verbindung | `void` (Fehler wären eine Ausnahme) |
| 11 | `PdoDriver::create()` | ``INSERT INTO `fahrzeuge` (`Fahrzeug_Name`, …) VALUES (?, …)``, neue ID 43, danach `get('43')` | `Zeile` mit `'FID' => 43` |
| 12 | `FieldMapper::ausgabe()` | dieselbe Zeile (keine versteckten Felder) | `Zeile` |
| 13 | `CodecRegistry::fuerAusgabe(['application/json'])` → `JsonCodec::encodeEinzeln()` | `'{"FID": 43, "Fahrzeug_Name": "Golf", "Leistung": 110, …}'` | `string` |
| 14 | `Response::roh(201, …)` + `mitHeader('Location', …/api.php/fahrzeuge/43)` | Status 201 | `Response` |
| 15 | `api.php`: `Response::senden()` | Ausgabe an den Browser | – |

Bis Schritt 4 ist alles Text, ab Schritt 9 sind alle Werte geprüft und haben den richtigen Typ. Ab Schritt 13 ist es wieder Text. **Typen werden also genau an einer Stelle umgewandelt: im `FieldMapper` mit dem `TypeCaster`.**

#### Beispiel 2: Liste mit Filter

```http
GET /MyEndPoint/api.php/fahrzeuge?Fahrzeug_Name=VW*&Leistung=110&sort=-Leistung&limit=2
```

| # | Klasse und Funktion | Ergebnis | Typ |
|---|---|---|---|
| 1 | `Request::fromGlobals()` | `parameter = ['Fahrzeug_Name' => 'VW*', 'Leistung' => '110', 'sort' => '-Leistung', 'limit' => '2']`. In der URL ist **alles** Text, auch `'110'` und `'2'` | `array<string, string>` |
| 2 | `QueryParser::parse()` | `filter`: `[feld: 'Fahrzeug_Name', op: 'like', wert: 'VW*']`, `[feld: 'Leistung', op: 'eq', wert: 110]`. `sort`: `[feld: 'Leistung', absteigend: true]`. `limit = 2`, `offset = 0` | `Query` |
| 3 | `PdoDriver::find()` | ``SELECT * FROM `fahrzeuge` WHERE `Fahrzeug_Name` LIKE ? AND `Leistung` = ? ORDER BY `Leistung` DESC LIMIT 2 OFFSET 0`` mit den Werten `['VW%', 110]`, dazu `SELECT COUNT(*)` mit demselben `WHERE` | `Ergebnisliste`: `['daten' => [Zeile, Zeile], 'gesamt' => 5]` |
| 4 | `FieldMapper::ausgabe()` für jede Zeile | API-Namen, ohne versteckte Felder | `list<Zeile>` |
| 5 | `Query::seite(5)` | `['gesamt' => 5, 'limit' => 2, 'offset' => 0]` | `Seite` |
| 6 | `JsonCodec::encodeListe()` | `'{"daten": [ … ], "gesamt": 5, "limit": 2, "offset": 0}'` | `string` |
| 7 | `Response::roh(200, …)` | | `Response` |

#### Beispiel 3: Fehler in der Eingabe

```http
POST /MyEndPoint/api.php/fahrzeuge
Content-Type: application/json

{"leistung": "viel", "farbe": "rot"}
```

1. `FieldMapper::eingabe()` prüft **alle** Felder und sammelt die Fehler, statt beim ersten abzubrechen:
   - `Unbekanntes Feld "farbe".`
   - `Feld "Leistung": ganze Zahl von 0 bis 65535 erwartet.` (die Meldung kommt vom `TypeCaster`, der Feldname vom `FieldMapper`)
   - `Pflichtfeld "Fahrzeug_Name" fehlt.` und die anderen fehlenden Pflichtfelder
   - `Erlaubte Felder: FID, Fahrzeug_Name, Leistung, FAID, FTID, TID, FHID`
2. Dann wirft er `HttpFehler(400, 'Ungültige Eingaben.', <die Liste>)`.
3. Die Ausnahme läuft an allen Aufrufern vorbei nach oben bis zum `try` in `Kernel::handle()`. Der `ReferenceChecker`, der Treiber und der Codec werden gar nicht erst aufgerufen.
4. `ErrorHandler::handle()` macht daraus `Response::json(400, ['fehler' => 'Ungültige Eingaben.', 'details' => [ … ]])`.

Das ist der wichtigste Unterschied zu heute: `fehler()` gibt sofort aus und beendet das Skript mit `exit`. In 2.0 **wirft** jede Klasse eine Ausnahme, und nur ganz oben wird geantwortet. Das kennst du aus Java: Exception werfen, an einer Stelle fangen (bei Spring z. B. mit `@ControllerAdvice`).

---

## 4. Einstieg: `api.php`

**Status:** ✅ P2: nur noch Einstiegspunkt (Autoloader, `ErrorHandler`, `(new Kernel(__DIR__))->handle()->senden()`).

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

### `Kernel` — `src/Http/Kernel.php` ✅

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
| `handle` | `?Request $request = null` | `Response` | führt den Ablauf aus. Fängt jede Ausnahme und gibt sie an den `ErrorHandler`. `null` = `Request::fromGlobals()` mit `grenzen.maxAnfrageBytes` aus der Config (die kennt `api.php` noch nicht), Tests geben einen Request herein |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `konfigurieren` | – | `void` | `ConfigLoader::load()` und `ConfigValidator::validate()`. Ist die Fehlerliste nicht leer → `ConfigFehler` |
| `verdrahten` | – | `void` | erzeugt `PluginFinder`, `ConnectionManager`, `SchemaCache`, `DriverFactory`, `CodecRegistry`. Keiner baut dabei schon eine Verbindung auf |
| `sicherheit` | `Request $request, Route $route` | `Kontext` | `SecurityCore` nur, wenn `SecurityCore::noetig()`. Sonst `Kontext::anonym()` |
| `controllerFuer` | `Route $route` | `Controller` | wählt den Controller zur Art der Route |
| `cors` | `Request $request, Response $antwort` | `Response` | `Access-Control-*`, `Vary` und `Cache-Control` wie heute in 6a. Bei aktiver Sicherheit kommt der Header-Name dazu |

**Wirft:** nichts nach außen. Jede Ausnahme wird zur `Response`.

**Welche Werte er verwendet:** Er bekommt einen `Request` und gibt eine `Response` zurück. Dazwischen hält er die `Config` (nur lesend) und die Dienste als Eigenschaften. So bekommt jede Klasse **dieselbe** Instanz, zum Beispiel denselben `ConnectionManager`, und es bleibt bei einer Datenbankverbindung pro Request.

**Was die Funktionen machen:**

- **`handle()`** ist der ganze Ablauf, in dieser Reihenfolge:
  1. `konfigurieren()` und `verdrahten()`.
  2. Den Router fragen. Bei `OPTIONS` (CORS-Vorabanfrage) sofort `Response::leer(204)` mit den CORS-Headern, noch vor Sicherheit und Datenbank.
  3. Den Body **einmal** dekodieren (`CodecRegistry::fuerEingabe()` → `decode()`) und mit `mitZeilen()` in den Request legen, dann mit `methodeBestimmen()` die echte Methode ermitteln und `mitMethode()` setzen.
  4. `sicherheit()` liefert den `Kontext`.
  5. `controllerFuer()` wählt den Controller und ruft dessen `handle()` auf.
  6. `cors()` ergänzt die Antwort.

  Um alles herum liegt ein `try`/`catch`: Jede Ausnahme geht an `ErrorHandler::handle()`, und auch dessen Antwort bekommt die CORS-Header. Ausgegeben wird nichts, das macht `api.php` mit `senden()`.
- **`konfigurieren()`** lädt die Config mit `ConfigLoader::load()` und prüft sie mit `ConfigValidator::validate()`. Ist die Liste der Fehler nicht leer, wirft er `ConfigFehler` mit dieser Liste. Die API arbeitet dann gar nicht erst los.
- **`verdrahten()`** erzeugt die Dienste in der Reihenfolge ihrer Abhängigkeiten:
  1. `PluginFinder` (braucht nur den Cache-Ordner)
  2. `ConnectionManager` (Verbindungen + Finder)
  3. `SchemaCache`
  4. `CodecRegistry` (Finder)
  5. `DriverFactory` (alles davor)

  Keiner davon baut schon eine Verbindung auf oder durchsucht einen Ordner. Das passiert erst, wenn jemand es braucht („lazy“).
- **`sicherheit()`** fragt `SecurityCore::noetig()`. Bei `false` gibt es `Kontext::anonym()`, und keine Sicherheitsklasse wird geladen. Bei `true` entsteht der `SecurityCore` und prüft. In P2, vor S1, ruft er stattdessen direkt den `TokenWaechter` auf, wenn `sicherheit.aktiv` ist.
- **`controllerFuer()`** übersetzt `Route::art` in einen Controller:

  | `Route::art` | Controller |
  |---|---|
  | `ressource` | `ResourceController` |
  | `uebersicht` | `OverviewController` |
  | `login` | `LoginController` |
  | `hilfe` | `HelpController` |
  | `openapi` | `OpenApiController` |
  | `convert` | `ConvertController` |

  Erzeugt wird nur der eine, der gebraucht wird.
- **`cors()`**: Steht der `Origin` des Browsers in `cors.erlaubteUrspruenge`, setzt er:
  - `Access-Control-Allow-Origin` mit genau diesem Origin
  - `Access-Control-Allow-Methods` und `Access-Control-Allow-Headers` (`Content-Type`, `X-HTTP-Method-Override`, bei aktiver Anmeldung auch den Header-Namen)
  - `Access-Control-Expose-Headers: Location`

  Immer gesetzt wird `Vary: Origin`, bei aktiver Anmeldung `Vary: Origin, Authorization` und `Cache-Control: private`. Ein fremder Origin bekommt keine CORS-Header, und der Browser blockiert die Antwort.

### `Request` — `src/Http/Request.php` ✅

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
| `zeilen` | `list<array<string, mixed>>` | der dekodierte Body, vom Kernel über `mitZeilen()` gesetzt. Leer, solange nicht dekodiert |

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `fromGlobals` (static) | `int $maxBytes` | `self` | baut den Request aus den Superglobals. Body größer als `$maxBytes` → `HttpFehler` 413 |
| `header` | `string $name` | `string` | Header ohne Rücksicht auf Groß-/Kleinschreibung, auch `REDIRECT_HTTP_*` (FastCGI). `''`, wenn er fehlt |
| `contentType` | – | `string` | MIME-Type ohne `; charset=…`, klein |
| `akzeptiert` | – | `list<string>` | gewünschte Formate: zuerst `?format=`, dann der `Accept`-Header nach q-Wert sortiert |
| `methodeBestimmen` | `array<string, mixed> $felder` | `string` | bei `POST` aus `_method`, `operation` oder `X-HTTP-Method-Override` (`UPDATE` → `PUT`). Unbekannt → `HttpFehler` 400 |
| `mitMethode` | `string $methode` | `self` | Kopie mit der Methode aus `methodeBestimmen()` |
| `mitZeilen` | `list<array<string, mixed>> $zeilen` | `self` | Kopie mit dem dekodierten Body, damit kein Controller ihn ein zweites Mal dekodieren muss |
| `basisUrl` | – | `string` | `http(s)://host/…/api.php` für Links und `Location` |

**Welche Werte er verwendet:** Fast alles ist **Text** (`string`), denn über HTTP kommt nur Text: Methode, Pfad, Header, Body. Auch `?Leistung=110` kommt als `'110'` an. In Zahlen umgewandelt wird erst im `FieldMapper`. `parameter` ist `array<string, string|array>`, weil PHP aus `?Leistung[gt]=100` ein verschachteltes Array macht: `['Leistung' => ['gt' => '100']]`. Die Header-Namen werden klein gespeichert, weil HTTP Groß- und Kleinschreibung bei Header-Namen nicht unterscheidet. Alle Eigenschaften sind `readonly`: Ein Request ändert sich nicht, „Änderungen“ ergeben eine Kopie.

**Was die Funktionen machen:**

- **`fromGlobals($maxBytes)`** ist die einzige Stelle, die PHPs Superglobals liest.
  - Aus `$_SERVER` kommen `REQUEST_METHOD`, `REQUEST_URI` (→ `pfad`, über `parse_url()` und `rawurldecode()`), `SCRIPT_NAME`, `HTTPS` und `REMOTE_ADDR`.
  - Die Header sind alle `HTTP_*`-Einträge, dazu `CONTENT_TYPE` und `CONTENT_LENGTH`, die PHP ohne `HTTP_` ablegt.
  - Die Parameter kommen aus `$_GET`, der Body aus `php://input`.
  - Zur Größe: Zuerst prüft er `Content-Length`, das geht schnell und noch vor dem Lesen. Dann liest er höchstens `$maxBytes + 1` Bytes. Ist es mehr, kommt 413.
  - Bei `multipart/form-data` baut er den Body aus `$_POST` als `a=1&b=2` nach.
- **`header($name)`** sucht den Namen klein geschrieben. Findet er ihn nicht, schaut er unter `REDIRECT_HTTP_…` nach: Dorthin legt Apache den `Authorization`-Header, wenn er über die Regel in `.htaccess` weitergereicht wurde. Gibt `''` zurück, wenn es ihn nicht gibt. Das ist heute `headerLesen()`.
- **`contentType()`** gibt nur den MIME-Type zurück: `'application/json; charset=utf-8'` → `'application/json'`.
- **`akzeptiert()`** liefert die gewünschten Formate in der Reihenfolge der Vorliebe. Mit `?format=csv` steht `'csv'` vorn. Aus `Accept: text/csv;q=0.9, application/json` wird `['application/json', 'text/csv']`, weil ein q-Wert ohne Angabe 1 ist. Die Liste mischt Kurznamen und MIME-Types, die `CodecRegistry` versteht beide.
- **`methodeBestimmen($felder)`** ändert nur etwas, wenn die Methode `POST` ist. HTML-Formulare können nur GET und POST, deshalb steht die gewünschte Methode in `_method`, in `operation` oder im Header `X-HTTP-Method-Override`. Erlaubt sind `GET`, `POST`, `PUT`, `UPDATE` (wird zu `PUT`), `PATCH` und `DELETE`, ohne Rücksicht auf Groß-/Kleinschreibung. Alles andere → 400 „Unbekannte Operation …“.
- **`mitMethode()`** und **`mitZeilen()`** geben eine Kopie mit dem neuen Wert zurück, wie die `with…`-Methoden unveränderlicher Klassen in Java.
- **`basisUrl()`** baut aus `https`, dem `Host`-Header und `skript` die Adresse der API, z. B. `http://localhost/MyEndPoint/api.php`. Der `Host` kommt vom Client. Er wird deshalb nur für Links genutzt, nie für eine Sicherheitsentscheidung.

### `Route` — `src/Http/Route.php` ✅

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

**Welche Werte sie verwendet:** nur Text oder `null`. `null` heißt „nicht angegeben“ und ist etwas anderes als ein leerer Text. Die `id` bleibt Text, auch wenn der Primärschlüssel eine Zahl ist: Ob `'5'` oder `'abc'` passt, entscheidet der Treiber anhand des Schemas. Deshalb ergibt `/fahrzeuge/abc` 404 (gibt es nicht) statt 400.

| Adresse | `art` | `ressource` | `id` | `thema` |
|---|---|---|---|---|
| `api.php` | `uebersicht` | `null` | `null` | `null` |
| `api.php/fahrzeuge` | `ressource` | `fahrzeuge` | `null` | `null` |
| `api.php/fahrzeuge/5` | `ressource` | `fahrzeuge` | `5` | `null` |
| `api.php/_login` | `login` | `null` | `null` | `null` |
| `api.php/_hilfe` | `hilfe` | `null` | `null` | `null` |
| `api.php/_hilfe/fahrzeuge` | `hilfe` | `fahrzeuge` | `null` | `fahrzeuge` |
| `api.php/fahrzeuge?_hilfe` | `hilfe` | `fahrzeuge` | `null` | `fahrzeuge` |
| `api.php/_hilfe/filter` | `hilfe` | `null` | `null` | `filter` |

Bei der Hilfe zu einer Ressource ist auch `ressource` gesetzt, denn sie ist durch die Wächter **dieser** Ressource geschützt (Variante C).

**Was die Funktion macht:** **`mitId()`** sagt, ob eine ID in der Adresse stand. Der `ResourceController` entscheidet damit zum Beispiel zwischen Liste und einzelnem Datensatz.

### `Router` — `src/Http/Router.php` ✅

**Aufgabe:** macht aus dem Pfad eine `Route`.

**Konstruktor:** `list<string> $ressourcen` (Namen aus der Config)

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `route` | `Request $request` | `Route` | schneidet `api.php`, `api` bzw. den Ordner ab, zerlegt den Rest mit `explode('/')` und ordnet ihn zu. `?_hilfe` → Hilfe. Unbekannte Ressource oder mehr als zwei Segmente → `HttpFehler` 404 mit Hinweis auf den Aufbau |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `segmente` | `string $pfad, string $skript` | `list<string>` | der Pfad nach dem Skript, ohne leere Teile |
| `reserviert` | `string $segment` | `?string` | `_login` → `login`, `_hilfe` → `hilfe`, `_openapi` → `openapi`, `_convert` → `convert`. Sonst `null` |

**Welche Werte er verwendet:** Er bekommt die Liste der Ressourcennamen (`list<string>`), um unbekannte Namen sofort abzuweisen, und gibt eine `Route` zurück. Die Datenbank kennt er nicht.

**Was die Funktionen machen:**

- **`route()`**:
  1. `segmente()` liefert die Teile des Pfads.
  2. Keine Teile → Übersicht.
  3. Beginnt der erste Teil mit `_`, fragt er `reserviert()`. Ein unbekannter reservierter Name ergibt 404.
  4. Sonst wird der erste Teil klein geschrieben und muss in der Liste der Ressourcen stehen, sonst 404 „Unbekannte Ressource "x". Vorhanden: fahrzeuge, fahrzeugtypen, …“.
  5. Der zweite Teil ist die ID, bei `_hilfe` das Thema.
  6. Mehr als zwei Teile ergeben 404 mit dem Hinweis auf den Aufbau `api.php/<ressource>/<id>`.
  7. Steht `_hilfe` in den Parametern, wird daraus eine Hilfe-Route für diese Ressource.
- **`segmente($pfad, $skript)`** schneidet den Anfang ab, wie heute in 6b. Er probiert `/MyEndPoint/api.php`, `/MyEndPoint/api` (ohne Endung, über `.htaccess`) und `/MyEndPoint` (nur der Ordner) und nimmt den längsten, der passt. Den Rest zerlegt er mit `explode('/')`, leere Teile fallen weg. Beispiel: `/MyEndPoint/api/fahrzeuge/5/` → `['fahrzeuge', '5']`.
- **`reserviert($segment)`** übersetzt die festen Namen: `_login` → `login`, `_hilfe` → `hilfe`, `_openapi` → `openapi`, `_convert` → `convert`, sonst `null`. Deshalb darf kein Ressourcenname mit `_` beginnen, das prüft der `ConfigValidator`.

### `Response` — `src/Http/Response.php` ✅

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

**Welche Werte sie verwendet:** `status` ist eine ganze Zahl (200, 201, 404 …), die Header eine Map Name → Wert, `body` fertiger **Text**. Die `Response` weiß nicht, ob der Text JSON oder CSV ist, das hat vorher der Codec entschieden.

**Was die Funktionen machen:**

- **`json($status, $daten)`** macht aus beliebigen Daten JSON, mit denselben Einstellungen wie heute `antwort()`:
  - Umlaute bleiben lesbar (`ä` statt `ä`).
  - `/` wird nicht maskiert.
  - Die Ausgabe ist eingerückt.
  - Kaputtes UTF-8 wird ersetzt, statt alles abbrechen zu lassen.

  Dazu setzt sie `Content-Type: application/json; charset=utf-8`.
- **`leer($status)`**: Antwort ohne Inhalt, z. B. 204 auf `OPTIONS`.
- **`roh($status, $body, $mimeType)`**: fertiger Text mit passendem `Content-Type`, z. B. eine CSV-Liste.
- **`mitHeader($name, $wert)`** setzt einen Header oder ersetzt einen gleichnamigen. Weil sie das Objekt selbst zurückgibt, lassen sich Aufrufe aneinanderhängen: erst `json(201, …)`, dann `mitHeader('Location', …)`.
- **`status()`**, **`body()`** und **`headerWert()`** sind zum Lesen da, für Tests und für den Kernel, der z. B. nach der Antwort noch CORS-Header ergänzt.
- **`senden()`** ist die **einzige** Stelle, die `http_response_code()`, `header()` und `echo` aufruft. Bei `HEAD` geht nur der Kopf raus.

Der Unterschied zu heute: `antwort()` gibt aus und beendet das Skript mit `exit`. Eine `Response` wird **zurückgegeben** und erst ganz am Ende gesendet. Deshalb lässt sich jede Antwort im Test prüfen, ohne dass etwas ausgegeben wird.

### `HttpFehler` — `src/Http/HttpFehler.php` ✅

**Aufgabe:** Ausnahme für jede Antwort mit Fehlercode. Ersetzt `fehler()`, das heute sofort ausgibt und das Skript beendet.

**Erbt von:** `RuntimeException`
**Konstruktor:** `int $status, string $meldung, list<string> $details = [], array<string, string> $header = [], ?Throwable $vorher = null` (Header z. B. `Allow`, `Retry-After`. `$vorher` ist die ursprüngliche Ausnahme, z. B. die `PDOException`)

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `status` | – | `int` | HTTP-Status |
| `details` | – | `list<string>` | genauere Angaben, z. B. ein Eintrag pro falschem Feld |
| `header` | – | `array<string, string>` | zusätzliche Header für die Antwort |

**Welche Werte sie verwendet:**
- `status`: der HTTP-Code als ganze Zahl.
- `meldung`: ein deutscher Satz, der als `fehler` in der Antwort steht.
- `details`: eine Liste genauerer Sätze, z. B. ein Satz pro falschem Feld.
- Header: eine Map, z. B. `['Allow' => 'GET, PUT, PATCH, DELETE']` bei 405.
- `vorher`: die ursprüngliche Ausnahme, wie `cause` in Java. Bei einem übersetzten Datenbankfehler hängt dort die `PDOException`. Der `ErrorHandler` zeigt ihre Meldung nur bei `debug`.

**Was die Funktionen machen:** `status()`, `details()` und `header()` geben die Werte zurück. Der Sinn der Klasse liegt im **Werfen**: Eine Klasse tief unten, z. B. der `FieldMapper`, wirft `new HttpFehler(400, 'Ungültige Eingaben.', $fehler)`. Die Ausnahme läuft an allen Aufrufern vorbei bis zum `catch` im Kernel. Keine Klasse dazwischen muss wissen, wie man antwortet.

### `ErrorHandler` — `src/Http/ErrorHandler.php` ✅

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

**Welche Werte er verwendet:** Er bekommt eine beliebige Ausnahme (`Throwable`, die gemeinsame Oberklasse von `Exception` und `Error`, ähnlich `Throwable` in Java) und gibt eine `Response` zurück. Mit `debug` (`bool`) entscheidet er, wie viel der Client erfährt: Im Betrieb steht in der Antwort nie, was im Server schiefging, nur dass etwas schiefging.

**Was die Funktionen machen:**

- **`registrieren()`** stellt zwei Netze auf, für Fehler, die nicht im `try` des Kernels passieren:
  - `set_error_handler()` macht aus PHP-Warnungen eine `ErrorException`, statt sie als HTML auszugeben. Eine Warnung vor dem ersten Header würde die Antwort zerstören.
  - `set_exception_handler()` fängt alles, was sonst niemand fängt, und gibt es über `handle()` und `senden()` aus.
- **`handle($e)`** prüft die Klasse der Ausnahme von speziell nach allgemein, wie mehrere `catch`-Blöcke in Java, und baut daraus `{fehler, details, hilfe}`:
  - `details` steht nur drin, wenn es welche gibt.
  - Bei 500 und 503 stehen die Details nur mit `debug` drin.
  - `hilfe` gibt es ab P3, der Link kommt aus `HelpBuilder::link()`.

  Nur 500 und 503 schreibt er mit `loggen()` ins Log. 4xx-Fehler hat der Client verursacht, die gehören nicht ins Server-Log.
- **`loggen($e)`** schreibt Klasse, Meldung, Datei und Zeile ins Log (XAMPP: `apache/logs/error.log`). Den Stacktrace schreibt er **nie** dazu: Schlägt `new PDO(…)` fehl, stünde unter PHP 8.1 das Datenbank-Passwort als Argument darin.

### `ActionGuard` — `src/Http/ActionGuard.php` 🧱 P3

**Aufgabe:** prüft die `aktionen` einer Ressource (`c`, `r`, `u`, `d`). Gilt für alle Aufrufer, auch ohne SecurityCore, und ist die Obergrenze für Rollen (S4).

**Konstruktor:** `array<string, string> $aktionen` (Ressource → Buchstaben, Standard `crud`)

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `aktion` (static) | `string $methode` | `string` | `GET` → `r`, `POST` → `c`, `PUT`/`PATCH` → `u`, `DELETE` → `d` |
| `erlaubt` | `string $ressource` | `string` | erlaubte Buchstaben, z. B. `r` |
| `pruefen` | `string $ressource, string $methode` | `void` | nicht erlaubt → `HttpFehler` 405 mit `Allow`-Header |
| `allow` | `string $ressource, bool $mitId` | `string` | Inhalt für den `Allow`-Header, z. B. `GET, OPTIONS` |

**Welche Werte er verwendet:** Die erlaubten Aktionen stehen als kurzer Text aus Buchstaben in der Config: `'crud'` (alles), `'r'` (nur lesen), `'cr'` (lesen und anlegen). Buchstaben statt einer Liste, weil man sie kurz schreiben und mit den Rechten einer Rolle (S4) einfach Zeichen für Zeichen vergleichen kann.

**Was die Funktionen machen:**

- **`aktion($methode)`** übersetzt die HTTP-Methode in den Buchstaben: `GET`/`HEAD` → `r`, `POST` → `c`, `PUT`/`PATCH` → `u`, `DELETE` → `d`.
- **`erlaubt($ressource)`** liest die Buchstaben der Ressource aus der Config, ohne Angabe `'crud'`.
- **`pruefen($ressource, $methode)`** schaut, ob der Buchstabe der Methode in `erlaubt()` vorkommt. Wenn nicht, wirft er 405 „Diese Aktion ist für "treibstoffe" nicht erlaubt.“ mit dem `Allow`-Header aus `allow()`.
- **`allow($ressource, $mitId)`** sagt, welche HTTP-Methoden zu dieser Adresse passen:
  - Ohne ID: `r` → `GET`, `c` → `POST`.
  - Mit ID: `r` → `GET`, `u` → `PUT, PATCH`, `d` → `DELETE`.
  - `OPTIONS` immer.

  Beispiel `treibstoffe` mit `'r'`: `GET, OPTIONS`.

### `Controller` — `src/Http/Controller/Controller.php` (Interface) ✅

**Aufgabe:** gemeinsame Schnittstelle aller Controller. Liegt heute als `src/Http/Controller.php` (mit BOM und Tippfehler) im Gerüst und wird verschoben, siehe [Abschnitt 17](#17-was-am-gerüst-zu-ändern-ist).

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | bearbeitet die Route |

**Welche Werte es verwendet:** Jeder Controller bekommt dieselben drei Objekte: den `Request` (was gefragt wurde), die `Route` (welche Ressource, welche ID) und den `Kontext` (wer fragt). Zurück kommt eine `Response`. Weil alle Controller dieselbe Schnittstelle haben, ruft der Kernel jeden gleich auf, ohne zu wissen, welcher es ist (Polymorphie wie bei Java-Interfaces).

### `ResourceController` — `src/Http/Controller/ResourceController.php` ✅

**Aufgabe:** CRUD einer Ressource (heute 6f und 6g). Kennt Treiber, Mapper und Codecs, aber kein SQL.

**Konstruktor:** `DriverFactory $treiber`, `CodecRegistry $codecs`, `QueryParser $parser`, `ReferenceChecker $verweise`, `array<string, Ressourcenconfig> $ressourcen`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | verteilt nach Methode, sonst 405 |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `liste` | `string $ressource, Request $request, Kontext $kontext` | `Response` | `QueryParser` → `Driver::find()` → `FieldMapper::ausgabe()` → `Codec::encodeListe()`. P3: Header `X-Total-Count`, `X-Limit`, `X-Offset` |
| `holen` | `string $ressource, string $id, Kontext $kontext` | `Response` | `Driver::get()`, `null` → 404 |
| `anlegen` | `string $ressource, Request $request, Kontext $kontext` | `Response` | Zeilen aus dem Request → `eingabe(neu: true)` → `beimSpeichern()` → `create()` → 201 mit `Location`. Mit ID → 405 |
| `aendern` | `string $ressource, string $id, Request $request, Kontext $kontext` | `Response` | `eingabe(neu: false)` → `beimSpeichern()` → `update()`. Ohne ID → 400 |
| `loeschen` | `string $ressource, string $id, Kontext $kontext` | `Response` | `get()` → `beimLoeschen()` → `delete()` → `{meldung, geloescht}`. Ohne ID → 400 |
| `treiberFuer` | `string $ressource, Kontext $kontext` | `Driver` | Verbindung aus dem Kontext (eigene Datenbank pro Kunde, S3b) oder von der Ressource |
| `mapperFuer` | `string $ressource, Driver $treiber` | `FieldMapper` | `new FieldMapper($treiber->schema(), …felder)` |

**Welche Werte er verwendet:** Innen arbeitet er nur mit `Zeile`-Arrays. Text gibt es nur am Anfang (die Zeilen aus dem Request, die der Codec schon dekodiert hat) und am Ende (die Ausgabe des Codecs). Aus dem `Kontext` nimmt er die Verbindung des Kunden (S3b). Bis dahin ist sie `null`, und es gilt die Verbindung der Ressource.

**Was die Funktionen machen:**

- **`handle()`** verteilt nach Methode und ID:

  | Methode | ohne ID | mit ID |
  |---|---|---|
  | `GET` | `liste()` | `holen()` |
  | `POST` | `anlegen()` | 405 „Zum Anlegen POST an api.php/fahrzeuge senden – ohne ID.“ |
  | `PUT`, `PATCH` | 400 „ID fehlt, z. B. PUT api.php/fahrzeuge/5“ | `aendern()` |
  | `DELETE` | 400 „ID fehlt …“ | `loeschen()` |
  | andere | 405 mit `Allow` | 405 mit `Allow` |
- **`liste()`**:
  1. Die Parameter sind die Query-Parameter. Kommt die Liste aus einem Formular (`POST` mit `_method=GET`), zählen dessen Felder mit, wie heute.
  2. `QueryParser::parse()` macht daraus eine `Query`.
  3. `find()` liefert die Zeilen, die `mapperFuer()`-Instanz übersetzt sie mit `ausgabe()`.
  4. `Codec::encodeListe()` mit `Query::seite()` erzeugt die Antwort.
- **`holen()`**: `get($id)`, bei `null` 404 „Datensatz "99" nicht gefunden.“, sonst `ausgabe()` und `encodeEinzeln()`.
- **`anlegen()`**:
  1. Die Zeilen aus dem Request nehmen. In P2 genau eine, ab P3 auch eine Liste, dann in einer `transaktion()`.
  2. `eingabe($zeile, neu: true)`, dann `beimSpeichern()`, dann `create()`.
  3. Antwort 201 mit `Location`: `basisUrl()` + `/fahrzeuge/` + die neue ID (über `FieldMapper::pk()`, mit `rawurlencode()`).
- **`aendern()`**:
  1. `get($id)` (gibt es den Datensatz? sonst 404).
  2. Viele Clients schicken das ganze Objekt zurück, samt ID. Steht der Primärschlüssel mit **derselben** ID im Body, wird er entfernt.
  3. `eingabe($zeile, neu: false)`. Bleibt nichts übrig → 400 „Keine Felder zum Ändern übergeben.“
  4. `beimSpeichern()`, `update()`, Antwort 200 mit dem neuen Stand.
- **`loeschen()`**:
  1. `get($id)` (sonst 404).
  2. `beimLoeschen()` (wird er noch verwendet? sonst 409).
  3. `delete()`.
  4. Antwort `{meldung: 'Datensatz "43" wurde gelöscht.', geloescht: <die Zeile>}`.
- **`treiberFuer()`**: `DriverFactory::fuer($ressource, $kontext->verbindung())`.
- **`mapperFuer()`** erzeugt den `FieldMapper` aus dem Schema des Treibers und den Feld-Einstellungen der Ressource.

### `OverviewController` — `src/Http/Controller/OverviewController.php` ✅

**Aufgabe:** `GET api.php` ohne Ressource (heute 6e): alle Ressourcen mit URL und Feldern, dazu `angemeldet`, wenn jemand angemeldet ist. Ab S4 nur die Ressourcen, die die Rolle sieht.

**Konstruktor:** `DriverFactory $treiber`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | `{hilfe, angemeldet?, ressourcen: {name: {url, felder: array<string, Feldinfo>}}}` |

**Welche Werte er verwendet:** Er baut ein verschachteltes Array: `ressourcen` → Name → `url` (Text) und `felder` (`array<string, Feldinfo>`). Mit Anmeldung kommt `angemeldet` dazu (`{name, email}` aus dem `Principal`).

**Was die Funktion macht:** **`handle()`** geht alle Ressourcen durch. Ab S4 nimmt er nur die, die `Kontext::sieht()` erlaubt. Für jede holt er das Schema über den Treiber und die sichtbaren Felder über `FieldMapper::felder()`. Die `url` ist `basisUrl()` + `/` + Name. Weil die Schemas aus dem `SchemaCache` kommen, braucht die Übersicht keine Abfrage an die Datenbank, wenn der Cache aktuell ist.

### `LoginController` — `src/Http/Controller/LoginController.php` ✅

**Aufgabe:** `POST api.php/_login` (heute `anmelden()` und `loginFehler()`). Prüft Benutzername oder E-Mail und Passwort und gibt einen Token aus. Ab S5 auch einen Kundenschlüssel.

**Konstruktor:** `array $sicherheit` (der Block `sicherheit` der Config), `ConnectionManager $verbindungen`, `bool $debug`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | Anmeldung aus → 404. Nicht `POST` oder mit ID → 405 (`Allow: POST`). `login` oder `passwort` fehlt → 400. Falsch → 401 (bei Klartext-Passwort mit Hinweis, nur bei `debug`). Richtig → 200 `{token, gueltigBis, benutzer{name, email}}` mit `Cache-Control: no-store` |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `loginFehler` | `PDOException $e` | `HttpFehler` | MySQL-Fehler 1049, 1054, 1146 → 500 „Die Login-Datenbank passt nicht zur Konfiguration …“ |

**Welche Werte er verwendet:**
- **Eingabe:** `login` und `passwort` als Text aus den Zeilen des Requests (JSON oder Formular).
- **Prüfung:** `Login::check()` gibt ein `Konto` zurück oder `null`.
- **Ausgabe:**
  - der `token` (Text, beginnt mit `mep1.`)
  - `gueltigBis` als Datum im Format `DATE_ATOM`, z. B. `2026-12-04T17:30:00+01:00`
  - `benutzer` mit Name und E-Mail

  Das Passwort steht nirgends in der Antwort. `Cache-Control: no-store` sorgt dafür, dass weder Browser noch Proxy den Token speichern.

**Was die Funktionen machen:**

- **`handle()`**:
  1. Anmeldung aus (`sicherheit.aktiv` ist `false`) → 404 „Die Anmeldung ist nicht eingeschaltet …“.
  2. Nicht `POST` oder eine ID in der Adresse → 405 mit `Allow: POST`.
  3. `login` oder `passwort` fehlt oder ist kein Text → 400.
  4. Die Verbindung `login` beim `ConnectionManager` holen und `Login::check()` aufrufen.
  5. `null` → 401 „Benutzername/E-Mail oder Passwort falsch.“ `KlartextPasswort` → ebenfalls 401, bei `debug` mit dem Hinweis auf `php bin/passwort-hash.php`.
  6. Ein Datenbankfehler geht an `loginFehler()`.
  7. Richtig: `Token::create(['k' => id, 'n' => name], secret, gueltigkeit)` → Antwort 200.
- **`loginFehler($e)`**: Die MySQL-Fehler 1049 (Datenbank gibt es nicht), 1054 (Spalte gibt es nicht) und 1146 (Tabelle gibt es nicht) sind Fehler beim Einrichten. Daraus wird 500 mit einem Hinweis, was in `config/gateway.php` bzw. `.env` zu prüfen ist. Alle anderen Fehler wirft er unverändert weiter.

### `OpenApiController` — `src/Http/Controller/OpenApiController.php` ➕ P3

**Aufgabe:** `GET api.php/_openapi` liefert die OpenAPI-Beschreibung, erzeugt aus dem Schema. Ersetzt die handgeschriebene `openapi.yaml`.

**Konstruktor:** `OpenApiBuilder $builder`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | `Response::json(200, $builder->build($kontext))` |

**Welche Werte er verwendet:** Er bekommt das OpenAPI-Dokument als verschachteltes Array vom `OpenApiBuilder` und gibt es als JSON aus. Swagger UI liest JSON genauso wie YAML.

**Was die Funktion macht:** **`handle()`** reicht den `Kontext` an `build()` weiter, damit ab S4 nur die Ressourcen der Rolle drinstehen, und antwortet mit `Response::json(200, …)`.

### `ConvertController` — `src/Http/Controller/ConvertController.php` ➕ P4

**Aufgabe:** `POST api.php/_convert` wandelt eine Datei um, ohne etwas zu speichern (z. B. CSV rein, XML raus).

**Konstruktor:** `CodecRegistry $codecs`, `array<string, int> $maxBytesProFormat`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | Codec nach `Content-Type` dekodiert, Codec nach `Accept` kodiert. Zu groß für das Format → 413 |

**Welche Werte er verwendet:** Er bekommt Text in einem Format und gibt Text in einem anderen zurück. Dazwischen sind es Zeilen. Ein Schema gibt es nicht, weil nichts gespeichert wird.

**Was die Funktion macht:** **`handle()`**:
1. Größe für das Eingabeformat prüfen (`maxAnfrageBytesProFormat`, z. B. 1 MB für XLSX) → 413.
2. Mit dem Codec zum `Content-Type` dekodieren.
3. Prüfen, dass jeder Wert ein einfacher Wert ist. Ein verschachtelter Wert ergibt 400, weil jedes Format flache Zeilen braucht.
4. Mit dem Codec zum `Accept`-Header `encodeListe()` aufrufen. Die Seite ist dabei `gesamt = limit = Anzahl`, `offset = 0`.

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

**Welche Werte er verwendet:** Er bekommt den Pfad des Ordners `config/` und gibt das Config-Array zurück. Die `.env`-Werte sind **immer Text**: `API_DEBUG=1` wird zu `'1'`, nicht zu `1` oder `true`. Deshalb vergleicht `gateway.php` mit `=== '1'`. Ein leerer Wert (`LOGIN_DB_NAME=`) ist der leere Text `''`.

**Was die Funktionen machen:**

- **`load($ordner)`**:
  1. Gibt es `config/.env`? Sonst: „config/.env fehlt. Bitte config/.env.example nach config/.env kopieren …“
  2. Gibt es `config/gateway.php`?
  3. Beginnt `gateway.php` mit den drei Bytes `EF BB BF` (UTF-8-BOM)? Dann bricht er ab, denn PHP würde diese Bytes vor dem ersten Header ausgeben.
  4. `readEnv()` liest die `.env`.
  5. `gateway.php` wird innerhalb einer kleinen Funktion geladen, die nur `$env` kennt. So sieht die Config keine anderen Variablen der API.
  6. Das Ergebnis muss ein Array sein.

  Die `.env`-Werte setzt er **nicht** mit `putenv()`. So wirkt eine Änderung sofort, und das Passwort steht nicht in der Umgebung des Prozesses.
- **`readEnv($datei)`** geht die Datei Zeile für Zeile durch:
  - Ein BOM in der ersten Zeile wird übersprungen. Leerzeilen und Zeilen mit `#` am Anfang werden ignoriert.
  - Jede andere Zeile muss `NAME=Wert` sein, optional mit `export` davor. Sonst kommt ein Fehler mit der Zeilennummer.
  - Steht der Wert in `"…"` oder `'…'`, wird er genau so übernommen, auch mit Leerzeichen und `#`.
  - Ohne Anführungszeichen fällt ein Kommentar am Zeilenende (` # …`) weg.

  ```dotenv
  DB_USER=root                 → 'DB_USER' => 'root'
  DB_PASS="geheim # mit Raute" → 'DB_PASS' => 'geheim # mit Raute'
  API_DEBUG=1   # Entwicklung  → 'API_DEBUG' => '1'
  LOGIN_DB_NAME=               → 'LOGIN_DB_NAME' => ''
  ```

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
| ~~`TREIBER`~~ | – | ✅ entfallen: Die Treiber kommen als Parameter `$treiber` |

**Änderungen:**

| Phase | Änderung |
|---|---|
| P2 ✅ | neue Signatur `validate(Config $config, list<string> $treiber = ['pdo']): list<string>`. `$treiber` sind die Typen der gefundenen Connectoren, die auch die `DriverFactory` kennt, statt fest `['pdo']`. `dsn` wird nur bei `pdo` geprüft |
| P2 | Regel „alle Ressourcen auf einer Verbindung“ fällt weg (mehrere Verbindungen) |
| P2 ✅ | `bausteine.ersetzen`: Klasse existiert und setzt das passende Interface um (`bausteine()`) |
| P3 | `aktionen` nur aus `c`, `r`, `u`, `d`. `verweise` zeigen auf existierende Ressourcen |
| S1 | Wächter gefunden, Abhängigkeiten erfüllt, Einstellungen vollständig |
| S3b | jede `verbindung` eines Kunden existiert |

Damit die Klasse übersichtlich bleibt, wird `validate()` in private Teilprüfungen aufgeteilt: `grenzen()`, `cors()`, `verbindungen()`, `ressourcen()`, `bausteine()`, `sicherheit()`. Jede gibt `list<string>` zurück.

**Welche Werte er verwendet:** Er bekommt die `Config` und gibt eine **Liste von Sätzen** zurück. Er sammelt alle Fehler, statt beim ersten aufzuhören: Wer die Config einrichtet, sieht alles auf einmal. Selbst wirft er nie. Was bei Fehlern passiert, entscheidet der Kernel (`ConfigFehler`).

**Was die Funktionen machen:**

- **`validate()`** prüft der Reihe nach:
  - `debug` ist `true` oder `false`.
  - `grenzen`: ganze Zahlen mit 1 ≤ `limitStandard` ≤ `limitMaximum`.
  - `cors.erlaubteUrspruenge`: jede Adresse wie `http://localhost:5173`, ohne `/` am Ende.
  - `verbindungen`: mindestens eine. Jede mit bekanntem Treiber und `dsn`, bei MySQL mit `host=` oder `unix_socket=` (`mysql:127.0.0.1;…` ohne `host=` würde PDO falsch verstehen).
  - `ressourcen`: mindestens eine. Jeder Name nur aus Kleinbuchstaben, Ziffern, `-` und `_`, nicht mit `_` am Anfang. Jede mit existierender Verbindung und mit `quelle`.
  - In Version 1 alle Ressourcen auf einer Verbindung.
  - Dann `sicherheit()`.
- **`sicherheit()`** prüft die Anmeldung:
  - **Immer**, auch bei ausgeschalteter Anmeldung: Die Login-Tabelle darf keine Ressource sein. Er vergleicht dafür den DSN der Login-Verbindung mit dem jeder Ressource und den Tabellennamen ohne Rücksicht auf Groß-/Kleinschreibung (Windows schreibt Tabellennamen klein).
  - **Nur bei `aktiv`:**
    - Die Login-Verbindung gibt es.
    - Tabelle und Spalten bestehen nur aus Buchstaben, Ziffern und `_`.
    - Der Header-Name ist gültig.
    - `TOKEN_SECRET` hat mindestens 32 Zeichen. In der Meldung steht der Wert nie.
    - Die Gültigkeit ist mindestens 60 Sekunden.
- **`text($wert)`** macht einen Wert für die Meldung lesbar: einfache Werte als Text, sonst den Typnamen (`array`). So entsteht keine Warnung „Array to string conversion“, wenn in der Config etwas Falsches steht.

### `ConfigFehler` — `src/Config/ConfigFehler.php` ✅

**Aufgabe:** Ausnahme für eine fehlerhafte Config. Wird zur Antwort 500.

**Erbt von:** `RuntimeException`
**Konstruktor:** `list<string> $fehler`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `fehler` | – | `list<string>` | alle Gründe (in der Antwort nur bei `debug`) |

**Welche Werte sie verwendet:** eine Liste von Sätzen, dieselbe, die `ConfigValidator::validate()` liefert, oder ein einzelner Satz vom `ConfigLoader` bzw. `ConnectionManager`.

**Was die Funktion macht:** **`fehler()`** gibt die Liste zurück. Der `ErrorHandler` schreibt sie immer ins Log, in der Antwort steht sie nur bei `debug`. Ohne `debug` sieht der Client nur „Konfiguration fehlerhaft“. Wie die Config aufgebaut ist, geht ihn nichts an.

---

## 7. Plugin

### `PluginFinder` — `src/Plugin/PluginFinder.php` ✅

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
| `cacheAktuell` | `string $datei, string $ordner` | `bool` | `filemtime()` von Cache, Ordner und den Dateien darin vergleichen (eine bearbeitete Datei ändert die Zeit des Ordners nicht) |
| `cacheSchreiben` | `string $datei, array $daten` | `void` | atomar: Temp-Datei, dann `rename()`. Nicht beschreibbar → Warnung ins Log |

| Ordner | Interface | Endung |
|---|---|---|
| `src/Connector/` | `Connector\Connector` | `…Connector.php` |
| `src/Codec/` | `Codec\Codec` | `…Codec.php` |
| `src/Security/` | `Security\Waechter` | `…Waechter.php` |

**Welche Werte er verwendet:**
- **Eingabe:** ein Ordner (Pfad als Text) und ein Interface-Name (`class-string`), z. B. `'Gateway\Codec\Codec'`.
- **Ergebnis:** eine Map Typ → Klassenname, z. B. `['json' => 'Gateway\Codec\JsonCodec', 'formular' => 'Gateway\Codec\FormCodec']`. Es sind **Namen**, keine Objekte. Erzeugt wird ein Objekt erst, wenn jemand den Baustein wirklich braucht.
- **Cache-Datei:** eine PHP-Datei, die genau diese Map zurückgibt. OPcache hält sie fertig im Speicher.

**Was die Funktionen machen:**

- **`finden()`**: Gibt es die Cache-Datei und ist sie aktuell, liest er sie. Aktuell heißt: `automatischSuchen` ist aus, oder die Datei ist neuer als der Ordner. Sonst sucht er mit `suchen()` und schreibt den Cache. Fehlt der Cache in Produktion, sucht er einmal und schreibt eine Warnung ins Log.
- **`neuSuchen()`** sucht immer und schreibt den Cache, für `bin/bausteine-aktualisieren.php`.
- **`pruefen()`** sucht, gibt aber nur die Meldungen zurück, für `bin/config-pruefen.php`.
- **`suchen()`** ist die eigentliche Suche:
  1. Die Endung ist der kurze Name des Interfaces (`Codec` → `*Codec.php`), der Namespace der des Interfaces.
  2. Für jede Datei: Klassenname = Namespace + Dateiname, laden mit `class_exists()` über den Autoloader. Eine leere Datei ergibt `false` → Meldung „enthält keine Klasse“.
  3. Mit Reflection (wie in Java) prüfen: Ist die Klasse instanziierbar (kein Interface, nicht abstrakt)? Setzt sie das Interface um?
  4. `verfuegbar()` ist `false` → nicht anbieten, Meldung „Abhängigkeit fehlt“.
  5. Zwei Klassen mit demselben `typ()` → die alphabetisch erste gewinnt, die zweite steht in den Meldungen.
- **`cacheDatei()`**: `cache/bausteine-<md5 des Interface-Namens>.php`, eine Datei pro Interface.
- **`cacheAktuell()`** vergleicht `filemtime()` von Cache und Ordner. Die Zeit eines Ordners ändert sich, wenn eine Datei darin hinzukommt, gelöscht oder umbenannt wird.
- **`cacheSchreiben()`** schreibt die Map als `<?php return [ … ];` erst in eine Temp-Datei mit zufälligem Namen und benennt sie dann um. Das Umbenennen ist atomar: Ein gleichzeitiger Request sieht entweder die alte oder die neue Datei, nie eine halbe. Ist `cache/` nicht beschreibbar, schreibt er eine Warnung ins Log und arbeitet ohne Cache weiter.

---

## 8. Connection und Connector

### `ConnectionManager` — `src/Connection/ConnectionManager.php` ✅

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
| `treiber` | `string $name` | `string` | der `treiber` der Verbindung aus der Config, z. B. `pdo`. Für die `DriverFactory`, ohne Verbindung aufzubauen |
| `schluessel` | `string $name` | `string` | eindeutiger Name für Caches: Treiber + DSN, URI oder Ordner, **ohne** Benutzer und Passwort |
| `schliessen` | – | `void` | alle offenen Verbindungen verwerfen (Worker-Modus, Tests) |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `aufbauen` | `string $name` | `object` | Ist eine Verbindung mit gleicher Config schon offen, wird sie mitbenutzt. Sonst Connector wählen (`ersetzen` vor gefunden), `verbinden()`. Fehler abfangen, nur `getMessage()` loggen → `VerbindungFehlgeschlagen` |
| `connectoren` | – | `array<string, class-string<Connector>>` | fragt den `PluginFinder` einmal |

**Wirft:** `ConfigFehler` (Name oder Treiber unbekannt), `VerbindungFehlgeschlagen` (→ 503)

**Welche Werte er verwendet:** Er bekommt die Verbindungen aus der Config (Name → `Verbindungsconfig`) und gibt die Verbindung als `object` zurück. Ein genauerer Typ geht nicht: `PDO`, `MongoDB\Database` und `SplFileInfo` haben keine gemeinsame Oberklasse. Das ist wie `Object` in Java. Wer die Verbindung abholt, ist der passende Treiber, und der weiß, was er bekommt. `offen` merkt sich die schon aufgebauten Verbindungen (Name → Objekt).

**Was die Funktionen machen:**

- **`get($name)`**: Liegt die Verbindung schon in `offen`, gibt er sie zurück. Sonst prüft er mit `hat()`, ob es sie gibt (sonst `ConfigFehler` „Unbekannte Verbindung …“), baut sie mit `aufbauen()` auf und merkt sie sich. Fragen drei Treiber in einem Request nach `fahrzeuge`, gibt es trotzdem nur ein `new PDO(…)`.
- **`hat($name)`** schaut nur in die Config und baut nichts auf.
- **`treiber($name)`** liest den `treiber` der Verbindung aus der Config, z. B. `pdo`. Die `DriverFactory` wählt damit die Treiberklasse, ohne dass eine Verbindung aufgebaut wird.
- **`schluessel($name)`** liefert einen Namen, der die Datenquelle eindeutig beschreibt, ohne Zugangsdaten:
  - PDO: `pdo|mysql:host=127.0.0.1;dbname=fahrzeugverwaltung;charset=utf8mb4`
  - MongoDB: die URI ohne Benutzer und Passwort (`mongodb://anna:geheim@db1` → `mongo|mongodb://db1|fahrzeuge`)
  - Datei: `datei|C:/xampp/daten`

  Der `SchemaCache` nutzt ihn als Schlüssel. Weil der Schlüssel in `cache/schema.php` landet, dürfen weder Benutzer noch Passwort darin stehen.
- **`schliessen()`** leert `offen`. PHP schließt eine `PDO`-Verbindung, sobald niemand mehr darauf verweist, so wie Javas Garbage Collector Objekte ohne Verweis aufräumt. Gebraucht wird das, wenn ein Prozess mehrere Requests bedient (Worker-Modus), und in Tests.
- **`aufbauen($name)`**:
  1. Ist schon eine Verbindung mit **gleicher** Config offen, wird sie mitbenutzt. Das passiert z. B., wenn `LOGIN_DB_NAME` leer ist und `login` deshalb auf dieselbe Datenbank zeigt wie `fahrzeuge`. Heute macht das `loginDb()`.
  2. Die Connector-Klasse zum `treiber` wählen: zuerst aus `ersetzen`, dann aus `connectoren()`. Keiner gefunden → `ConfigFehler` „Unbekannter Treiber …“.
  3. Den Connector erzeugen und `verbinden($config)` aufrufen.
  4. Geht das schief, schreibt er nur `getMessage()` ins Log, z. B. `Verbindung "fahrzeuge": SQLSTATE[HY000] [1045] Access denied for user 'root'@'localhost'`, und wirft `VerbindungFehlgeschlagen('fahrzeuge')`. Die ursprüngliche Ausnahme reicht er **nicht** weiter: In ihrem Stacktrace stünde das Passwort.
- **`connectoren()`** fragt den `PluginFinder` beim ersten Aufruf und merkt sich die Antwort. Ohne Finder (`null`) ist das Ergebnis `[]`, dann gilt nur `ersetzen`.

### `VerbindungFehlgeschlagen` — `src/Connection/VerbindungFehlgeschlagen.php` ✅

**Aufgabe:** Ausnahme, wenn die Datenbank nicht erreichbar ist. Wird zur Antwort 503. Die Meldung enthält weder Host noch Benutzer noch Passwort.

**Erbt von:** `RuntimeException`
**Konstruktor:** `string $verbindung`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `verbindung` | – | `string` | Name der Verbindung aus der Config |

**Welche Werte sie verwendet:** nur den Namen der Verbindung aus der Config, z. B. `'fahrzeuge'`. Host, Benutzer und Passwort kennt sie gar nicht, deshalb können sie auch nicht in die Antwort geraten.

**Was die Funktion macht:** **`verbindung()`** gibt den Namen zurück. Dass es eine eigene Klasse gibt, hat einen Grund: Der `ErrorHandler` erkennt sie mit `instanceof` und antwortet mit 503 statt 500. 503 heißt: Die API ist in Ordnung, die Datenbank aber gerade nicht erreichbar, später noch einmal versuchen. In Java würde man dafür ebenfalls eine eigene Exception-Klasse anlegen.

### `Connector` — `src/Connector/Connector.php` (Interface) ✅

**Aufgabe:** Schnittstelle für jedes Backend. Ein Connector baut nur die Verbindung auf.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `typ` (static) | – | `string` | so heißt er in der Config (`treiber`) |
| `verfuegbar` (static) | – | `bool` | Sind die nötige Extension und Bibliothek da? |
| `verbinden` | `Verbindungsconfig $config` | `object` | baut die Verbindung auf, wirft bei Fehler |

**Welche Werte es verwendet:** Hinein geht die `Verbindungsconfig` einer Verbindung, heraus kommt die fertige Verbindung als `object`. `typ()` und `verfuegbar()` sind **statisch**: Der `PluginFinder` fragt sie an der Klasse ab, ohne ein Objekt zu erzeugen. So kann er Bausteine aussortieren, deren Extension fehlt, bevor jemand sie benutzt.

### Connector-Bausteine

| Datei | Status | `typ()` | `verfuegbar()` prüft | `verbinden()` liefert | braucht aus der Config |
|---|---|---|---|---|---|
| `PdoConnector.php` | ✅ | `pdo` | Extension `pdo` und mindestens ein PDO-Treiber (`PDO::getAvailableDrivers()`) | `PDO` mit `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES = false`, nicht persistent | `dsn`, `user`, `pass` |
| `MongoConnector.php` | 🧱 P4 | `mongo` | Extension `mongodb` und Klasse `MongoDB\Client` | `MongoDB\Database` | `uri`, `datenbank` |
| `FileConnector.php` | 🧱 P4 | `datei` | immer `true` | `SplFileInfo` des Ordners. Prüft, ob er existiert und lesbar ist | `ordner`, `format` |

**Was die Bausteine machen:**

- **`PdoConnector::verbinden()`** ruft `new PDO($dsn, $user, $pass, $optionen)` auf:
  - `ERRMODE_EXCEPTION`: Jeder Datenbankfehler wird zur `PDOException`, keiner geht still verloren.
  - `FETCH_ASSOC`: Jede Zeile ist eine Map Spalte → Wert, ohne zusätzliche Nummern-Schlüssel.
  - `EMULATE_PREPARES = false`: Die Datenbank bereitet die Abfrage wirklich vor. Deshalb kommen Zahlen als `int` zurück (`43` statt `'43'`).
  - Nicht persistent: Jeder Request hat seine eigene Verbindung. So kann kein Zustand (z. B. eine offene Transaktion) in den nächsten Request hinüberwandern.
- **`MongoConnector::verbinden()`** erzeugt `new MongoDB\Client($uri)` und gibt `selectDatabase($datenbank)` zurück. Die eigentliche Verbindung baut der MongoDB-Treiber erst beim ersten Befehl auf.
- **`FileConnector::verbinden()`** prüft, ob der Ordner existiert und lesbar ist, und gibt ihn als `SplFileInfo` zurück. Eine Verbindung im eigentlichen Sinn gibt es bei Dateien nicht.

---

## 9. Driver und Schema

### `Driver` — `src/Driver/Driver.php` (Interface) ✅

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

**Welche Werte es verwendet:** Ein- und Ausgabe sind `Zeile`-Arrays mit **echten** Spaltennamen und schon geprüften Werten. Die `id` ist Text, weil sie aus der URL kommt. Nur der Treiber kennt den Typ des Primärschlüssels und wandelt sie um.

**Was die Funktionen machen:**

- **`get()`** gibt `null` zurück, wenn es den Datensatz nicht gibt, und wirft keine Ausnahme: „nicht gefunden“ ist bei einer Suche normal. Ob daraus 404 wird, entscheidet der Controller.
- **`create()`** und **`update()`** geben den Datensatz so zurück, wie er **danach** in der Datenbank steht. Die Datenbank kann Werte selbst setzen (neue ID, Standardwerte, `ON UPDATE CURRENT_TIMESTAMP`), und der Client soll sehen, was wirklich gespeichert ist.
- **`delete()`** gibt `false` zurück, wenn es nichts zu löschen gab.
- **`count()`** bekommt nur eine Map Feld → Wert, keine ganze `Query`. Mehr braucht der `ReferenceChecker` nicht: „Wie viele Fahrzeuge haben `FTID = 3`?“
- **`faehigkeiten()`** sagt, was ein Backend kann, z. B. `['transaktionen' => true]`. Die API fragt das, bevor sie etwas versucht, das nicht geht.
- **`transaktion($arbeit)`** (P3) funktioniert wie `TransactionTemplate.execute()` in Spring: Transaktion beginnen, `$arbeit()` aufrufen, bestätigen. Wirft `$arbeit` eine Ausnahme, wird alles zurückgenommen und die Ausnahme weitergeworfen.

### `DriverFactory` — `src/Driver/DriverFactory.php` ✅

**Aufgabe:** gibt den Treiber für eine Ressource zurück. Die API sagt nicht „baue die Verbindung auf“, sondern „gib mir den Treiber für `fahrzeuge`“.

**Konstruktor:** `ConnectionManager $verbindungen`, `SchemaCache $schemaCache`, `array<string, Ressourcenconfig> $ressourcen`, `?CodecRegistry $codecs = null` (nur für den `FileDriver`, P4)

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

**Welche Werte sie verwendet:** die Ressourcen aus der Config und eine Map `'<ressource>|<verbindung>'` → `Driver` mit den Treibern, die in diesem Request schon erzeugt wurden. Der Schlüssel enthält die Verbindung, weil derselbe Name `fahrzeuge` ab S3b für jeden Kunden auf eine andere Datenbank zeigen kann.

**Was die Funktionen machen:**

- **`fuer($ressource, $verbindung)`**:
  1. Unbekannte Ressource → `ConfigFehler`.
  2. `$verbindung` ist `null`? Dann gilt die Verbindung der Ressource aus der Config.
  3. Gibt es den Treiber für `'fahrzeuge|fahrzeuge'` schon, kommt derselbe zurück, sonst erzeugt ihn `erzeugen()`.

  Eine Verbindung baut dabei niemand auf, das macht der Treiber erst beim ersten Zugriff.
- **`ressourcen()`** gibt die Namen aus der Config zurück: `['fahrzeuge', 'fahrzeugtypen', 'fahrzeugarten', 'treibstoffe', 'fahrzeughalter']`.
- **`schemaAlle()`** holt für jede Ressource `fuer(…)->schema()`. Weil die Schemas aus dem `SchemaCache` kommen, kostet das meist keine Abfrage.
- **`erzeugen()`**:
  1. `ConnectionManager::treiber()` liefert z. B. `pdo`, `TREIBER` die Klasse `PdoDriver`. Unbekannt → `ConfigFehler`.
  2. Der `PdoDriver` bekommt dazu die `quellen`: alle Ressourcen auf **derselben** Verbindung mit ihrer Tabelle, z. B. `['fahrzeuge' => 'fahrzeuge', 'fahrzeugtypen' => 'fahrzeugtypen', …]`. Die braucht er für Verweise und die Namensregel.
  3. Der `FileDriver` (P4) bekommt den Codec zum `format` der Verbindung über `CodecRegistry::nachTyp()`.

### `PdoDriver` — `src/Driver/PdoDriver.php` ✅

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

**Welche Werte er verwendet:**
- Die Verbindung nur als **Name**. Die `PDO`-Verbindung holt er erst mit `pdo()`, wenn er sie braucht. Kommt das Schema aus dem Cache und ist die Eingabe falsch, wird nie eine Verbindung aufgebaut.
- Werte gehen **nur** über `?`-Platzhalter in die Datenbank. Namen von Tabellen und Spalten kommen nur aus Config und Schema und stehen in Backticks.
- `FEHLER` ist eine Map MySQL-Fehlercode → `[HTTP-Status, Meldung]`, genau die heutige `MYSQL_FEHLER`:

  | Code | Status | Meldung |
  |---|---|---|
  | 1048 | 400 | Ein Pflichtfeld ist leer. |
  | 1062 | 409 | Ein Datensatz mit diesem Wert existiert bereits. |
  | 1264 | 400 | Eine Zahl liegt außerhalb des erlaubten Bereichs. |
  | 1265, 1366 | 400 | Ein Wert passt nicht zum Spaltentyp. |
  | 1292 | 400 | Ein Datum oder eine Uhrzeit ist ungültig. |
  | 1406 | 400 | Ein Text ist zu lang. |
  | 1451 | 409 | Der Datensatz wird noch von einer anderen Tabelle verwendet. |
  | 1452 | 400 | Ein Verweis zeigt auf einen Datensatz, den es nicht gibt. |

  Die meisten davon passieren nicht mehr, weil `FieldMapper` und `ReferenceChecker` vorher prüfen. Sie bleiben als zweites Netz.

**Was die öffentlichen Funktionen machen** (SQL am Beispiel `fahrzeuge`):

| Funktion | SQL | Ergebnis |
|---|---|---|
| `schema()` | keins, wenn der Cache aktuell ist | `SchemaCache::holen()` mit dem Schlüssel der Verbindung + `fahrzeuge` und `fn() => $this->schemaLesen()` |
| `find($query)` | ``SELECT * FROM `fahrzeuge` WHERE … ORDER BY … LIMIT 2 OFFSET 0``, dann ``SELECT COUNT(*) FROM `fahrzeuge` WHERE …`` | `['daten' => [Zeile, …], 'gesamt' => 5]`. `limit` und `offset` stehen direkt im SQL, sie sind schon als ganze Zahlen geprüft |
| `get('43')` | ``SELECT * FROM `fahrzeuge` WHERE `FID` = ?`` mit `43` | die Zeile oder `null`. Passt die ID nicht zum Typ, gibt es gar keine Abfrage |
| `create($zeile)` | ``INSERT INTO `fahrzeuge` (`Fahrzeug_Name`, `Leistung`, …) VALUES (?, ?, …)`` | `lastInsertId()` liefert `'43'` (immer Text), danach `get('43')` |
| `update('43', $zeile)` | ``UPDATE `fahrzeuge` SET `Leistung` = ? WHERE `FID` = ?`` | danach `get('43')`, `null` → 404. `rowCount()` hilft hier nicht: MySQL meldet 0, wenn sich kein Wert geändert hat |
| `delete('43')` | ``DELETE FROM `fahrzeuge` WHERE `FID` = ?`` | `rowCount() > 0` |
| `count(['FTID' => 3])` | ``SELECT COUNT(*) FROM `fahrzeuge` WHERE `FTID` = ?`` | `12` |
| `faehigkeiten()` | – | `['transaktionen' => true]` |
| `transaktion($arbeit)` | `beginTransaction()`, `commit()`, bei Fehler `rollBack()` | was `$arbeit()` zurückgibt |

Jede Abfrage steht in `try`/`catch (PDOException $e)`, und im `catch` steht `throw $this->fehlerUebersetzen($e)`.

**Was die internen Funktionen machen:**

- **`pdo()`**: `ConnectionManager::get($this->verbindung)`.
- **`schemaLesen()`** führt ``SHOW FULL COLUMNS FROM `fahrzeuge` `` aus. Jede Zeile wird zur `Feldinfo`:

  | Spalte von MySQL | wird zu |
  |---|---|
  | `Field` | Name des Felds |
  | `Type`, z. B. `smallint(5) unsigned` | `typ` unverändert, dazu `TypeCaster::fromSql()` → `datentyp: int, min: 0, max: 65535` |
  | `Key = 'PRI'` | `pk: true` |
  | `Extra` enthält `auto_increment` | `auto: true` |
  | `Null = 'YES'` | `null: true` |
  | `Null = 'NO'`, kein `Default`, nicht `auto` | `pflicht: true` |
  | `Comment` | `beschreibung` (P3) |

  Danach ergänzt `verweiseLesen()` die Verweise.
- **`verweiseLesen()`** liest zuerst die echten Fremdschlüssel aus `INFORMATION_SCHEMA.KEY_COLUMN_USAGE`. Gezählt werden nur Ziele, die in `quellen` stehen. Die Tabellennamen werden dafür klein verglichen, weil Windows sie klein speichert. Danach gilt für Spalten ohne Verweis die Namensregel: Heißt die Spalte wie der Primärschlüssel einer anderen Tabelle, verweist sie darauf. So wird `fahrzeuge.FTID` zum Verweis auf `fahrzeugtypen`.
- **`primaerschluesselNamen()`** liefert für die Namensregel den Primärschlüssel jeder Tabelle in `quellen`, klein geschrieben:

  ```text
  ftid → fahrzeugtypen.FTID     faid → fahrzeugarten.FAID     tid → treibstoffe.TID
  fhid → fahrzeughalter.FHID    fid  → fahrzeuge.FID
  ```

  Tabellen ohne oder mit zusammengesetztem Primärschlüssel fehlen. Heißen zwei Primärschlüssel gleich (beide `id`), fallen beide weg, weil die Regel dann nicht eindeutig ist.
- **`idPruefen('5')`** wandelt die ID mit `TypeCaster::cast()` in den Typ des Primärschlüssels um:

  | Eingabe | Primärschlüssel `int unsigned` | Primärschlüssel `varchar(10)` |
  |---|---|---|
  | `'5'` | `5` | `'5'` |
  | `'005'` | `5` | `'005'` |
  | `'5abc'` | `null` | `'5abc'` |
  | `'-1'` | `null` (unter 0) | `'-1'` |

  `null` heißt: Diesen Datensatz kann es nicht geben. Daraus wird 404 und nicht 400, weil die Adresse falsch ist und nicht die Eingabe.
- **`where($filter, &$werte)`** gibt den SQL-Text zurück und füllt **gleichzeitig** die Liste der Werte. Das `&` heißt: Die Funktion ändert die Variable des Aufrufers (Übergabe per Referenz). In Java gibt es das nicht, dort würde man ein kleines Objekt mit SQL und Werten zurückgeben.

  | `Bedingung` | SQL | Wert |
  |---|---|---|
  | `eq`, `Leistung`, `110` | `` `Leistung` = ? `` | `110` |
  | `like`, `Fahrzeug_Name`, `'VW*'` | `` `Fahrzeug_Name` LIKE ? `` | `'VW%'` |
  | `like`, `Fahrzeug_Name`, `'50%*'` | `` `Fahrzeug_Name` LIKE ? `` | `'50\%%'`: `%` und `_` sind bei `LIKE` Platzhalter und werden mit `\` maskiert, `*` wird zu `%` |
  | P3: `gt`, `Leistung`, `100` | `` `Leistung` > ? `` | `100` |
  | P3: `in`, `FTID`, `[1, 3]` | `` `FTID` IN (?, ?) `` | `1`, `3` |

  Mehrere Bedingungen werden mit `AND` verbunden. Ohne Filter ist das Ergebnis `''`.
- **`orderBy()`**: `[Leistung absteigend, Fahrzeug_Name aufsteigend]` → ``ORDER BY `Leistung` DESC, `Fahrzeug_Name` ASC``. Ohne Angabe sortiert er nach dem Primärschlüssel, sonst wäre die Reihenfolge zufällig und `offset=100` könnte einen Datensatz doppelt oder gar nicht zeigen.
- **`bezeichner()`**: `Fahrzeug_Name` → `` `Fahrzeug_Name` ``. Ein `` ` `` im Namen wird verdoppelt. Die Namen kommen ohnehin nur aus Config und Schema, das ist ein zweiter Schutz.
- **`fehlerUebersetzen($e)`** liest den MySQL-Code aus `$e->errorInfo[1]`. `getCode()` passt nicht, das ist der SQLSTATE, ein Text wie `'23000'`. Steht der Code in `FEHLER`, gibt er `new HttpFehler(409, 'Ein Datensatz mit diesem Wert existiert bereits.', vorher: $e)` zurück, sonst `$e` selbst (→ 500). Die Meldung der Datenbank sieht der Client nur bei `debug`, über `vorher`.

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

**Welche Werte er verwendet:** MongoDB speichert Dokumente (BSON) statt Zeilen. Die Feldnamen und Typen stehen in der Config, weil MongoDB kein Schema hat. Die ID `_id` ist meist eine `ObjectId` aus 24 Hex-Zeichen, z. B. `65f1c0e2a4b3d2e1f0a9b8c7`.

**Was die internen Funktionen machen:**

- **`filterUebersetzen()`**:
  - `Leistung eq 110` → `['Leistung' => 110]`
  - `Leistung gt 100` → `['Leistung' => ['$gt' => 100]]`
  - `Fahrzeug_Name like 'VW*'` → `['Fahrzeug_Name' => ['$regex' => '^VW.*']]`. Der Text um den `*` geht durch `preg_quote()`, damit ein `.` im Suchwort keine Regex-Bedeutung bekommt.
  - `in` → `['$in' => [1, 3]]`
- **`idUmwandeln()`**: 24 Hex-Zeichen werden zur `ObjectId`, sonst bleibt die ID Text bzw. wird bei einer Zahlen-`_id` zur Zahl. Passt sie nicht → `null` (404).
- **`dokumentZuZeile()`** übernimmt nur die oberste Ebene, weil eine `Zeile` flach ist. `ObjectId` wird zu Text, ein Datum zu `Y-m-d H:i:s`.
- **`fehlerUebersetzen()`**: Code 11000 (Schlüssel doppelt) → 409, alles andere unverändert.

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

**Welche Werte er verwendet:** Die ganze Datei wird zu einer Liste von Zeilen (`list<Zeile>`) und im Speicher bearbeitet. Den Codec bekommt er von der `DriverFactory`. Es ist derselbe, den die HTTP-Schicht für `text/csv` nimmt, deshalb sieht eine CSV-Datei genauso aus wie eine CSV-Antwort der API.

**Was die internen Funktionen machen:**

- **`datei()`**: Pfad aus Ordner, `quelle` und `format`, z. B. `C:/xampp/daten/fahrzeuge.csv`.
- **`lesen()`** sperrt die Datei gemeinsam (`flock(LOCK_SH)`, mehrere Leser gleichzeitig dürfen) und dekodiert sie mit dem Codec.
- **`schreiben()`** schreibt in eine Temp-Datei und ersetzt die alte mit `rename()`. Damit zwei gleichzeitige Requests nicht dieselbe ID vergeben, halten `create()`, `update()` und `delete()` eine exklusive Sperre (`LOCK_EX`) vom Lesen bis zum `rename()`.
- **`filtern()`** prüft jede Zeile gegen die Bedingungen, sortiert mit `usort()` und schneidet mit `array_slice()` die Seite heraus.
- **`naechsteId()`**: höchste ID + 1, bei leerer Datei 1.

Weil immer die ganze Datei gelesen wird, ist der `FileDriver` nur für kleine Datenmengen gedacht, z. B. ein paar hundert Zeilen.

### `SchemaCache` — `src/Schema/SchemaCache.php` ✅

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

**Welche Werte er verwendet:**
- **Datei:** `cache/schema.php` ist eine PHP-Datei, die ein Array zurückgibt: Schlüssel → `{zeit, schema}`. `zeit` ist die Unix-Zeit, zu der das Schema gelesen wurde.
- **`maxAlter`:** Sekunden als `int`, `0` heißt: nie von selbst erneuern.
- **`$lesen`:** ein `callable`, also eine Funktion als Wert, wie ein `Supplier<Schema>` in Java. Er wird nur aufgerufen, wenn das Schema fehlt.
- **Schlüssel:** z. B. `pdo|mysql:host=127.0.0.1;dbname=fahrzeugverwaltung;charset=utf8mb4|fahrzeuge`.

**Was die Funktionen machen:**

- **`holen($schluessel, $lesen)`**:
  1. `laden()` (nur beim ersten Aufruf im Request).
  2. Gibt es den Eintrag und ist er jung genug (`maxAlter = 0` oder `time() - zeit < maxAlter`), kommt er sofort zurück.
  3. Sonst `$lesen()` aufrufen, mit der aktuellen Zeit eintragen und `speichern()`.
- **`leeren()`** löscht die Datei und den Inhalt im Speicher. Nötig nach jeder Änderung an den Tabellen (`ALTER TABLE`), sonst kennt die API die neue Spalte nicht. Dafür gibt es `bin/schema-aktualisieren.php`.
- **`laden()`** lädt die Datei mit `include`. OPcache hält sie fertig übersetzt im Speicher, das ist schneller als jede Abfrage an `INFORMATION_SCHEMA`.
- **`speichern()`** schreibt mit `var_export()` als `<?php return [ … ];` in eine Temp-Datei und benennt sie um, wie der `PluginFinder`. Ist `cache/` nicht beschreibbar, schreibt er eine Warnung ins Log, und die API liest das Schema bei jedem Request neu.

> OPcache merkt eine geänderte Datei erst nach `opcache.revalidate_freq` Sekunden (Standard: 2). So lange kann ein anderer Request noch das alte Schema sehen.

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

**Welche Werte er verwendet:** Er hat keinen Zustand, alle Methoden sind statisch, wie bei `java.lang.Math`. Aus einem SQL-Typ als Text macht er eine `Typinfo`. Aus einem Eingabewert beliebigen Typs (`mixed`) macht er einen `Wert` mit dem Typ, den die Datenbank erwartet. Was ankommt, hängt vom Format ab: JSON kann `110`, `"110"`, `true` oder `null` liefern, ein Formular immer nur Text.

**Was die Funktionen machen:**

- **`fromSql($sqlTyp)`** zerlegt den Typ in Grundtyp, Angaben in Klammern und `unsigned`. Aus `int(10) unsigned` werden `int`, `10` und `unsigned`. Dann gilt:

  | SQL-Typ | `Typinfo` |
  |---|---|
  | `tinyint(1)`, `boolean` | `datentyp: bool` |
  | `smallint(5) unsigned` | `datentyp: int, min: 0, max: 65535` |
  | `int(11)` | `datentyp: int, min: -2147483648, max: 2147483647`. Die `11` ist nur eine Anzeigebreite und keine Grenze |
  | `year` | `datentyp: int, min: 1901, max: 2155` |
  | `decimal(6,2)` | `datentyp: decimal, stellen: 6, nachkomma: 2` |
  | `float`, `double` | `datentyp: float` |
  | `varchar(50)` | `datentyp: string, laenge: 50` (Zeichen) |
  | `text` | `datentyp: string, laenge: 65535, bytes: true` |
  | `enum('PKW','LKW')` | `datentyp: string, werte: ['PKW', 'LKW']` |
  | `set('a','b')` | wie `enum`, dazu `mehrfach: true` |
  | `date` | `datentyp: datetime, format: 'Y-m-d'` |
  | `datetime`, `timestamp` | `datentyp: datetime, format: 'Y-m-d H:i:s'` |
  | `time` | `datentyp: string, format: 'H:i:s'` |
  | `json` | `datentyp: string, format: 'json'` |
  | alles andere, z. B. `geometry` | `datentyp: string`, die Datenbank prüft selbst |

  Die ENUM-Werte liest er aus dem **unveränderten** Text, damit die Schreibweise der Datenbank erhalten bleibt.
- **`cast($wert, $typ)`**: `null` bleibt `null`, denn ob ein Feld leer sein darf, entscheidet der `FieldMapper`. Eine Liste oder ein Objekt → „einzelner Wert erwartet, keine Liste“. Sonst je nach `datentyp`:

  | `datentyp` | wird angenommen | Ergebnis | abgelehnt mit der Meldung |
  |---|---|---|---|
  | `int` (0–65535) | `110`, `'110'`, `' 0110 '`, `5.0`, `true` | `110`, `110`, `110`, `5`, `1` | `'viel'`, `5.5` → „ganze Zahl erwartet“. `70000` → „ganze Zahl von 0 bis 65535 erwartet“ |
  | `bool` | `true`, `1`, `'1'`, `'true'`, `'ja'` bzw. `false`, `0`, `'0'`, `'false'`, `'nein'`, egal ob groß oder klein | `1` bzw. `0` | `'vielleicht'` → „Ja/Nein erwartet (true/false, 1/0 oder ja/nein)“ |
  | `float` | `4.2`, `'4.2'`, `'4,2'`, `4` | `4.2` bzw. `4.0` (`float`) | `'abc'` → „Zahl erwartet“. Bei `unsigned` `-1` → „Zahl ab 0 erwartet“ |
  | `decimal` (6,2) | `'12,50'`, `12.5`, `'0012.50'` | `'12.5'` (Text) | `'12.345'` → „höchstens 2 Nachkommastellen erlaubt“. `'12345'` → „Zahl zu groß: höchstens 4 Stellen vor dem Komma“ |
  | `datetime` (`Y-m-d`) | `'2026-12-24'`, `'24.12.2026'` | `'2026-12-24'` | `'31.02.2026'` → „Datum erwartet (JJJJ-MM-TT oder TT.MM.JJJJ)“ |
  | `datetime` (`Y-m-d H:i:s`) | `'2026-12-24 18:30'`, `'2026-12-24T18:30:00'`, `'24.12.2026 18:30'`, `'2026-12-24'` | `'2026-12-24 18:30:00'`, nur Datum → `00:00:00` | → „Datum mit Uhrzeit erwartet (JJJJ-MM-TT hh:mm[:ss])“ |
  | `string` mit `laenge: 10` | `'Golf'` | `'Golf'` | 11 Zeichen → „höchstens 10 Zeichen erlaubt“ |
  | `string` mit `werte` | `'pkw'` | `'PKW'` | `'Bus'` → „erlaubt sind nur: PKW, LKW“ |
  | `string` mit `format: 'H:i:s'` | `'8:30'` | `'8:30:00'` | → „Uhrzeit erwartet (hh:mm oder hh:mm:ss)“ |
  | `string` mit `format: 'json'` | `'{"a": 1}'` | unverändert | `'{a: 1}'` → „gültiges JSON erwartet“ |

  Warum `decimal` Text bleibt: Ein `float` kann viele Dezimalzahlen nicht genau speichern, aus `12.50` könnte `12.4999…` werden. Als Text geht der Wert unverändert an die Datenbank, die ihn exakt umrechnet. In Java nähme man dafür `BigDecimal`.

  Die Meldungen enthalten **keinen** Feldnamen und keinen Punkt am Ende. Den Rest ergänzt der Aufrufer: `Feld "Leistung": … .` bei einer Eingabe, `Filter "Leistung": … .` bei einem Filter.
- **`fromName()`** (P4) baut eine `Typinfo` aus der Config, z. B. `fromName('int', ['min' => 0])` → `datentyp: int, min: 0`. Für MongoDB und Dateien, die keinen SQL-Typ haben.
- **`dezimalkomma()`** ersetzt das Komma nur, wenn es genau eins gibt und keinen Punkt: `4,2` → `4.2`. `1.234,5` bleibt, wie es ist, und wird dann abgelehnt, statt falsch gelesen zu werden.
- **`wertFinden()`** vergleicht ENUM-Werte ohne Rücksicht auf Groß-/Kleinschreibung (wie MySQL) und gibt die Schreibweise der Datenbank zurück.
- **`bereich()`** baut den Text „ganze Zahl von 0 bis 65535 erwartet“.
- **`GANZZAHLEN`**: Bei `bigint unsigned` endet der Bereich bei `PHP_INT_MAX`, weil PHP keine vorzeichenlosen 64-Bit-Zahlen kennt (Java auch nicht).
- **`TEXTE`**: Die Grenzen von `TEXT` und `BLOB` zählen **Bytes**, die von `VARCHAR` **Zeichen**. Ein `ä` ist in UTF-8 zwei Bytes lang. Deshalb zählt `cast()` bei `bytes: true` mit `strlen()`, sonst mit `mb_strlen()`.

### `FieldMapper` — `src/Mapping/FieldMapper.php` ✅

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

**Welche Werte er verwendet:** das `Schema` der Ressource (die `Feldinfo` jeder Spalte) und ab P3 die Feld-Einstellungen aus der Config (`name`, `aliase`, `versteckt`, `nurLesen`, `nurSchreiben`, `beschreibung`). Hinein kommen ungeprüfte Daten (`array<string, mixed>`), heraus eine `Zeile` mit echten Spaltennamen und umgewandelten Werten.

**Was die Funktionen machen:**

- **`eingabe($daten, $neu)`** arbeitet wie heute `felderPruefen()`, nur ohne die Verweise. Die prüft danach der `ReferenceChecker`.
  1. `ohneSteuerfelder()` entfernt `_method`, `operation` und alles mit `_` am Anfang.
  2. Für jedes Feld:
     1. Den Namen mit `spalte()` angleichen. Unbekannt → „Unbekanntes Feld "farbe".“
     2. P3: Versteckte Felder werden wie unbekannte gemeldet, damit niemand erfährt, dass es sie gibt. `nurLesen`-Felder werden abgelehnt.
     3. Beim Ändern (`$neu = false`) der Primärschlüssel → „Der Primärschlüssel "FID" kann nicht geändert werden.“
     4. Eine Liste als Wert → „Feld "Leistung" muss ein einzelner Wert sein, keine Liste.“
     5. Text wird getrimmt. Leerer Text in einer Spalte, die `NULL` erlaubt, wird zu `null` (ein leeres Formularfeld).
     6. `TypeCaster::cast()`, außer bei `null` und bei leerem Text in einem Pflichtfeld. Fehler → „Feld "Leistung": ganze Zahl von 0 bis 65535 erwartet.“
  3. Pflichtfelder (`pflicht: true`): Beim Anlegen müssen sie da sein, und auch beim Ändern dürfen sie nicht geleert werden → „Pflichtfeld "Fahrzeug_Name" fehlt.“ Ein Feld, zu dem es schon eine Meldung gibt, wird nicht zusätzlich gemeldet.
  4. Gab es ein unbekanntes Feld, kommt zum Schluss „Erlaubte Felder: FID, Fahrzeug_Name, Leistung, …“ dazu.
  5. Gibt es Fehler, wirft er `HttpFehler(400, 'Ungültige Eingaben.', <alle Meldungen>)`.

  Beispiel `PATCH` mit `{"fahrzeug_name": " Golf ", "leistung": "110"}` → `['Fahrzeug_Name' => 'Golf', 'Leistung' => 110]`.
- **`ausgabe($zeile)`** benennt die Spalten in API-Namen um (P3, `name`) und entfernt versteckte und `nurSchreiben`-Felder, z. B. eine Spalte mit einem Passwort-Hash. Die Werte bleiben, wie sie sind: Dank `EMULATE_PREPARES = false` kommen Zahlen schon als `int`, `decimal` kommt als Text (`'12.50'`).
- **`spalte($name)`**: `'fahrzeug_name'` → `'Fahrzeug_Name'`, P3 ein Alias `'kw'` → `'Leistung'`, `'farbe'` → `null`. Heute `spalteFinden()`.
- **`filterWert($spalte, $wert)`** prüft einen einzelnen Filterwert wie ein Eingabefeld: trimmen, `TypeCaster::cast()`. Fehler → `InvalidArgumentException('Filter "Leistung": ganze Zahl von 0 bis 65535 erwartet.')`. Der `QueryParser` sammelt diese Meldungen.
- **`felder()`**: alle sichtbaren `Feldinfo` unter ihrem API-Namen, für Übersicht, Hilfe und OpenAPI.
- **`pk()`**: der API-Name des Primärschlüssels, z. B. `'FID'`, oder `null`.
- **`ohneSteuerfelder()`** ist statisch, weil sie kein Schema braucht. Der Kernel nutzt sie auch, bevor es überhaupt einen `FieldMapper` gibt.

### `ReferenceChecker` — `src/Mapping/ReferenceChecker.php` ✅

**Aufgabe:** prüft Verweise beim Speichern und Löschen. Fragt dafür den Treiber der Zielressource statt direkt per SQL. Das funktioniert deshalb mit jedem Backend und ab P4 auch über Backend-Grenzen hinweg.

**Konstruktor:** `DriverFactory $treiber`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `beimSpeichern` | `string $ressource, Zeile $zeile, ?string $verbindung = null` | `void` | für jedes Feld mit Verweis: gibt es den Ziel-Eintrag (`Driver::count()` > 0)? Sonst `HttpFehler` 400, alle Fehler gesammelt |
| `beimLoeschen` | `string $ressource, Zeile $zeile, ?string $verbindung = null` | `void` | Wird der Datensatz noch verwendet (`Driver::count()` > 0)? Dann `HttpFehler` 409 mit Ressource, Spalte und Anzahl |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `verweiseAuf` | `string $ressource, ?string $verbindung` | `list<array{ressource: string, spalte: string, ziel: string}>` | alle Felder anderer Ressourcen, die auf diese verweisen (aus `DriverFactory::schemaAlle()`) |

Ab S4 wird die Meldung beim Löschen für Aufrufer verallgemeinert, die die verwendende Ressource nicht sehen dürfen.

**Welche Werte er verwendet:** die `DriverFactory`, eine `Zeile` mit echten Spaltennamen und schon umgewandelten Werten, und aus dem Schema den `verweis` jedes Felds (`{ressource: 'fahrzeugtypen', spalte: 'FTID'}`). `$verbindung` reicht er an die `DriverFactory` weiter, damit ab S3b auch die Ziele in der Datenbank des Kunden gesucht werden.

**Was die Funktionen machen:**

- **`beimSpeichern('fahrzeuge', $zeile)`**:
  1. Das Schema von `fahrzeuge` holen.
  2. Für jedes Feld mit Verweis und einem Wert, der nicht leer ist: `fuer('fahrzeugtypen')->count(['FTID' => 3])`.
  3. Ist das Ergebnis 0, z. B. bei `FTID` 99 → „Feld "FTID": Eintrag "99" gibt es in "fahrzeugtypen" nicht.“
  4. Alle Fehler sammeln, dann `HttpFehler(400, 'Ungültige Eingaben.', …)`.

  Warum `count()` statt `get()`: Ein Fremdschlüssel darf auch auf eine andere eindeutige Spalte zeigen als den Primärschlüssel, und `get()` sucht nur nach dem Primärschlüssel.

  Ein Unterschied zu heute: `felderPruefen()` meldet Typfehler und fehlende Verweise in **einer** Antwort. In 2.0 läuft der `ReferenceChecker` erst, wenn der `FieldMapper` nichts zu beanstanden hat. Ein Verweis lässt sich nur mit einem gültigen Wert prüfen, und bei falscher Eingabe spart das die Abfragen.
- **`beimLoeschen('fahrzeugtypen', $zeile)`**:
  1. `verweiseAuf()` sagt, wer auf `fahrzeugtypen` zeigt.
  2. Für jeden Treffer z. B. `fuer('fahrzeuge')->count(['FTID' => 3])`.
  3. Größer als 0 → `HttpFehler(409, 'Der Datensatz wird noch in "fahrzeuge" verwendet (Spalte FTID, Anzahl: 12).')`. Wie heute beim ersten Treffer.
- **`verweiseAuf('fahrzeugtypen')`** geht `schemaAlle()` durch und sammelt alle Felder, deren `verweis.ressource` diese Ressource ist: `[['ressource' => 'fahrzeuge', 'spalte' => 'FTID', 'ziel' => 'FTID']]`. `ziel` ist die Spalte in `fahrzeugtypen`, deren Wert gesucht wird. Für `fahrzeuge` ist die Liste leer, weil nichts auf Fahrzeuge zeigt.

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

**Welche Werte er verwendet:** den Namen der Ressource und eine `Zeile`. Ein Schema kennt er nicht, also auch keine Typen. Das ergänzen erst die Klassen aus `bin/klassen-erzeugen.php`, z. B. `Fahrzeuge::getLeistung(): int`.

**Was die Funktionen machen:**

- **`get('Leistung')`** gibt den Wert zurück. Ist das Feld nicht gesetzt, wirft er eine `InvalidArgumentException`, statt still `null` zu liefern. Ein Tippfehler im Feldnamen fällt so sofort auf.
- **`set('Leistung', 110)`** setzt den Wert und gibt das Objekt zurück, deshalb lassen sich Aufrufe aneinanderhängen. Der Rückgabetyp `static` heißt: Bei einer Unterklasse `Fahrzeuge` kommt auch ein `Fahrzeuge` zurück und kein `Record`.
- **`has()`**, **`ressource()`** und **`toArray()`** sind zum Lesen da. `toArray()` gibt die `Zeile` zurück, die z. B. ein Treiber speichern kann.
- **`fromArray('fahrzeuge', $zeile)`** erzeugt mit `new static(…)` ein Objekt der Klasse, an der es aufgerufen wird: `Fahrzeuge::fromArray(…)` ergibt ein `Fahrzeuge`.

---

## 11. Query

Namespace `Gateway\Query`.

### `Query` — `src/Query/Query.php` ✅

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

**Welche Werte sie verwendet:** Alles ist schon geprüft. Die Filter haben echte Spaltennamen und Werte mit dem richtigen Typ, `limit` und `offset` sind ganze Zahlen im erlaubten Bereich. Die Eigenschaften sind `readonly`: Kein Treiber kann die Abfrage aus Versehen ändern. Erzeugt wird sie vom `QueryParser` oder direkt im Code, z. B. von `bin/umziehen.php` für Seiten zu je 500 Datensätzen.

**Was die Funktion macht:** **`seite(5)`** → `['gesamt' => 5, 'limit' => 2, 'offset' => 0]`. `gesamt` kommt als Parameter, weil erst der Treiber nach der Abfrage weiß, wie viele Treffer es insgesamt gibt.

### `QueryParser` — `src/Query/QueryParser.php` ✅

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

**Welche Werte er verwendet:** `limitStandard` und `limitMaximum` aus der Config (heute 100 und 1000), die URL-Parameter als Text-Map und den `FieldMapper` für Namen und Werte. Heraus kommt eine `Query`.

**Was die Funktionen machen:**

- **`parse($parameter, $mapper)`**:
  1. Die Steuerparameter aus `STEUER` herausnehmen. Namen mit `_` am Anfang (`_method`, `_hilfe`) werden übergangen.
  2. `limit` mit `zahl()`: ohne Angabe 100, sonst 1 bis 1000 → „limit muss eine ganze Zahl von 1 bis 1000 sein.“ `offset`: ab 0 → „offset muss eine ganze Zahl ab 0 sein.“
  3. `sort` muss Text sein → „sort muss ein Text sein, z. B. sort=name,-leistung“, dann `sortierung()`.
  4. Jeder andere Parameter ist ein Filter und geht an `bedingung()`.
  5. Alle Fehler sammeln. Gibt es welche → `HttpFehler(400, 'Ungültige Parameter.', …)`.
- **`zahl()`** prüft mit `filter_var(…, FILTER_VALIDATE_INT)`: `'20'` geht, `'20.5'`, `'abc'` und `''` nicht.
- **`sortierung('Marke,-Leistung')`** zerlegt am Komma und lässt leere Teile weg. Ein `-` vorn heißt absteigend. Jeder Name geht durch `spalte()`, ein unbekannter → „Unbekannte Sortierspalte "x".“
- **`bedingung()`**:
  - Unbekanntes Feld → „Unbekannter Filter "farbe". Erlaubt: FID, Fahrzeug_Name, …“
  - Ein leerer Wert ist kein Filter (leeres Formularfeld).
  - Enthält der Wert `*`, wird `op: like` daraus. Der Wert bleibt Text und wird nicht gegen den Typ geprüft, denn `'11*'` ist keine Zahl.
  - Sonst `op: eq` mit `filterWert()`.
  - Eine Liste als Wert → „Filter "Leistung" muss ein einzelner Wert sein.“ Ab P3 ist genau das die Schreibweise mit Operator: `?Leistung[gt]=100` kommt bei PHP als `['gt' => '100']` an und wird zu `op: gt, wert: 100`. `?FTID[in]=1,3` wird am Komma zerlegt, jeder Teil geht durch `filterWert()`.

| URL-Parameter | Teil der `Query` |
|---|---|
| (nichts) | `limit: 100, offset: 0`, keine Filter, keine Sortierung |
| `?FTID=3` | Filter `FTID eq 3` |
| `?fahrzeug_name=VW*` | Filter `Fahrzeug_Name like 'VW*'` |
| `?sort=-Leistung&limit=2&offset=4` | Sortierung `Leistung` absteigend, `limit: 2, offset: 4` |
| `?Leistung=viel` | Fehler „Filter "Leistung": ganze Zahl von 0 bis 65535 erwartet.“ |

---

## 12. Codec

Namespace `Gateway\Codec`.

### `Codec` — `src/Codec/Codec.php` (Interface) ✅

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

**Welche Werte es verwendet:** Hinein geht Text, heraus kommen Zeilen und umgekehrt. `decode()` gibt `list<array<string, mixed>>` zurück und **nicht** `list<Zeile>`: Die Werte sind noch ungeprüft und die Namen noch nicht angeglichen. Wie sie aussehen, hängt vom Format ab. JSON liefert `3` als Zahl, ein Formular `'3'` als Text. Erst der `FieldMapper` macht daraus eine `Zeile`.

**Was die Funktionen machen:**

- **`typ()`** und **`verfuegbar()`** sind statisch, wie beim `Connector`.
- **`mimeTypes()`**: Der erste ist der `Content-Type` der Antwort.
- **`liest()`** und **`schreibt()`**: Der `SqlCodec` nimmt keine Eingaben an, weil SQL als Eingabe zu riskant zu zerlegen wäre. Der `FormCodec` schreibt keine Antworten, weil niemand Formular-kodierte Antworten braucht.
- **`encodeListe()`** und **`encodeEinzeln()`** sind getrennt, weil JSON eine Liste in eine Hülle packt (`{daten, gesamt, limit, offset}`), einen einzelnen Datensatz aber nicht. Bei CSV ist ein einzelner Datensatz eine Kopfzeile plus eine Zeile.

### `CodecRegistry` — `src/Codec/CodecRegistry.php` ✅

**Aufgabe:** wählt den Codec zum `Content-Type` und zum `Accept`-Header. Ersetzt die Formaterkennung in `eingabeLesen()`.

**Konstruktor:** `?PluginFinder $finder`, `list<string> $abschalten = []`, `array<string, class-string<Codec>> $ersetzen = []`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `fuerEingabe` | `string $contentType, string $body` | `Codec` | passender Codec. Ohne `Content-Type` und mit `{` am Anfang → JSON (wie heute). Keiner passt → `HttpFehler` 415 |
| `fuerAusgabe` | `list<string> $akzeptiert` | `Codec` | der erste passende aus `Request::akzeptiert()`. `*/*` oder nichts → JSON. Keiner passt → `HttpFehler` 406 |
| `alle` | – | `array<string, Codec>` | alle verfügbaren Codecs (für `_hilfe/formate`) |
| `nachTyp` | `string $typ` | `Codec` | Codec über seinen Kurznamen, z. B. `csv` für den `FileDriver`. Unbekannt → `ConfigFehler` |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `codecs` | – | `array<string, class-string<Codec>>` | einmal vom `PluginFinder`, danach `abschalten` und `ersetzen` angewendet |

**Welche Werte sie verwendet:**
- eine Map Typ → Klassenname vom `PluginFinder`, z. B. `json` → `JsonCodec`
- `abschalten`: eine Liste von Typen, die nicht angeboten werden, z. B. `['sql']`
- `ersetzen`: eine Map Typ → eigene Klasse

Jeder Codec wird höchstens einmal erzeugt und dann wiederverwendet.

**Was die Funktionen machen:**

- **`fuerEingabe($contentType, $body)`**:
  1. Kein `Content-Type`, `application/x-www-form-urlencoded` oder `text/plain`, und der Body beginnt mit `{` oder `[` → JSON, wie bisher. (`curl -d` ohne `-H` schickt „Formular“, `fetch()` mit einem Text-Body schickt `text/plain`.)
  2. Kein `Content-Type` oder `text/plain` ohne `{` → Formular, wie bisher. Ein leerer Body braucht keinen Codec (`api.php` liest dann keine Felder).
  3. Sonst der Codec, in dessen `mimeTypes()` der `Content-Type` steht und der `liest()`. `…+json` zählt als `application/json`.
  4. Keiner passt → 415 mit der Liste der Formate, die angenommen werden.
- **`fuerAusgabe($akzeptiert)`** geht die Liste aus `Request::akzeptiert()` der Reihe nach durch. Ein Kurzname (`csv`) wird mit `typ()` verglichen, ein MIME-Type mit `mimeTypes()`. Der erste Codec, der passt und `schreibt()`, gewinnt. `*/*` oder eine leere Liste → JSON, `application/*` → der erste passende. Keiner passt → 406 mit der Liste der möglichen Formate. `api.php` gibt `?format=` allein herein: Ein ausdrücklich gewünschtes Format, das es nicht gibt, ist 406 und fällt nicht still auf JSON zurück. Die Wahl passiert vor dem Speichern, also legt ein `POST …?format=csv` nichts an, solange es CSV nicht gibt.
- **`alle()`** erzeugt alle verfügbaren Codecs, für `_hilfe/formate`.
- **`nachTyp('csv')`** gibt den Codec über seinen Kurznamen zurück, für den `FileDriver`. Unbekannt → `ConfigFehler`, denn dann steht in der Config ein Format, das es nicht gibt.
- **`codecs()`** fragt den `PluginFinder` einmal, nimmt die Typen aus `abschalten` heraus und setzt die Klassen aus `ersetzen` ein.

### Codec-Bausteine

| Datei | Status | `typ()` | MIME | liest | schreibt | Abhängigkeit | Besonderheiten und interne Methoden |
|---|---|---|---|---|---|---|---|
| `JsonCodec.php` | ✅ | `json` | `application/json` | ✅ | ✅ | – | `decode`: Objekt → eine Zeile, P3 auch eine Liste von Objekten, sonst 400. `encode…`: ohne `\u`-Umlaute, `decimal` als Text |
| `FormCodec.php` | ✅ | `formular` | `application/x-www-form-urlencoded`, `multipart/form-data` | ✅ | – | – | `decode`: `parse_str()` → eine Zeile. `multipart` hat der `Request` schon in Text verwandelt |
| `CsvCodec.php` | 🧱 P3 | `csv` | `text/csv` | ✅ | ✅ | – | `trennzeichen(string $kopfzeile): string` (`;`, `,`, Tab), `ohneBom(string $text): string`, `maskieren(string $zelle): string` (`=`, `+`, `-`, `@` am Anfang → `'` davor, gegen CSV-Injection). Leere Zelle → `null`. Ausgabe mit `;` und BOM für deutsches Excel |
| `TsvCodec.php` | ➕ P3 | `tsv` | `text/tab-separated-values` | ✅ | ✅ | – | wie CSV mit Tabulator |
| `XmlCodec.php` | ➕ P3 | `xml` | `application/xml` | ✅ | ✅ | `ext-dom` | `<datensaetze><datensatz><Feld>…`, nur Elemente. Leeres Element → `null`. Externe Entities aus (`LIBXML_NONET`, nie `LIBXML_NOENT`) |
| `SqlCodec.php` | ➕ P3 | `sql` | `application/sql` | – | ✅ | – | `INSERT`-Statements. Braucht den Tabellennamen: `fuerQuelle(string $quelle): self` vor dem Kodieren |
| `YamlCodec.php` | ➕ P4 | `yaml` | `application/x-yaml` | ✅ | ✅ | `symfony/yaml` | |
| `XlsxCodec.php` | ➕ P4 | `xlsx` | `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` | ✅ | ✅ | `phpoffice/phpspreadsheet` | eigenes Größenlimit (`maxAnfrageBytesProFormat`) |

Die Text-Ausgabe der Hilfe ist kein Codec, die übernimmt der `TextRenderer`.

**Was die Bausteine machen:**

- **`JsonCodec`**
  - `decode()` ruft `json_decode($body, true)` auf. Kaputtes JSON oder etwas anderes als ein Objekt (z. B. `5` oder `"Golf"`) → 400 „Ungültiges JSON. Erwartet wird ein Objekt, z. B. {"name": "Golf"}.“ Ein Objekt wird zu einer Zeile, ab P3 eine Liste von Objekten zu mehreren. Die JSON-Typen bleiben erhalten: `3` ist `int`, `"3"` ist `string`, `true` ist `bool`.
  - `encode…()` schreibt mit denselben Einstellungen wie `Response::json()`. `decimal` bleibt Text (`"12.50"`), denn JavaScript würde lange Dezimalzahlen sonst runden.
- **`FormCodec`**: `parse_str('Fahrzeug_Name=Golf&Leistung=110')` → `['Fahrzeug_Name' => 'Golf', 'Leistung' => '110']`. Alle Werte sind Text, ein leeres Feld ist `''`. Achtung: PHP macht aus `.` und Leerzeichen in Feldnamen `_`.
- **`CsvCodec`**
  - `decode()`:
    1. `ohneBom()`: Excel setzt die drei BOM-Bytes an den Anfang.
    2. `trennzeichen()`: Welches Zeichen (`;`, `,` oder Tab) kommt in der Kopfzeile am häufigsten vor?
    3. Die Zeilen mit `str_getcsv()` zerlegen. Das versteht auch Anführungszeichen und Zeilenumbrüche in einer Zelle.
    4. Die Kopfzeile liefert die Feldnamen, jede weitere Zeile wird zu einer Zeile. Eine leere Zelle wird `null`, eine Zeile mit falscher Anzahl Werte → 400.
  - `encode…()`: Kopfzeile aus den Feldnamen, Trennzeichen `;` und ein BOM am Anfang, damit das deutsche Excel Umlaute richtig zeigt. `maskieren()` setzt ein `'` vor Texte, die mit `=`, `+`, `-` oder `@` beginnen: Aus `=SUMME(A1)` wird `'=SUMME(A1)`, und Excel führt keine Formel aus (CSV-Injection). Zahlen werden nicht maskiert.
- **`TsvCodec`**: wie CSV, immer mit Tabulator.
- **`XmlCodec`**: `<datensaetze><datensatz><FID>43</FID><Fahrzeug_Name>Golf</Fahrzeug_Name></datensatz></datensaetze>`. Beim Lesen mit `LIBXML_NONET`, ohne externe Entities (Schutz vor XXE). Alle Werte sind Text, ein leeres Element wird `null`.
- **`SqlCodec`**: ``INSERT INTO `fahrzeuge` (`FID`, `Fahrzeug_Name`) VALUES (43, 'Golf');``. Text kommt in `'…'`, `'` und `\` werden verdoppelt. `null` wird `NULL`, Zahlen bleiben Zahlen. Den Tabellennamen kennt ein Codec nicht, deshalb gibt `fuerQuelle('fahrzeuge')` eine Kopie mit Tabellennamen zurück.
- **`YamlCodec`**: `Yaml::parse()` und `Yaml::dump()` aus `symfony/yaml`. `verfuegbar()` ist `class_exists(Yaml::class)`.
- **`XlsxCodec`**: das erste Tabellenblatt, Zeile 1 sind die Feldnamen. XLSX ist eine ZIP-Datei: Eine kleine Datei kann im Speicher sehr groß werden, deshalb gibt es ein eigenes Größenlimit.

---

## 13. Help

Namespace `Gateway\Help`. Alles in **P3**.

### `HelpController` — `src/Help/HelpController.php` 🧱 P3

**Aufgabe:** beantwortet `_hilfe`, `_hilfe/<ressource>`, `_hilfe/filter|formate|fehler` und `?_hilfe`. Setzt `Controller` um.

**Konstruktor:** `HelpBuilder $builder`, `TextRenderer $text`

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `handle` | `Request $request, Route $route, Kontext $kontext` | `Response` | Thema aus der Route. Bei `?format=text` oder `Accept: text/plain` als Text, sonst JSON |

**Welche Werte er verwendet:** das Thema aus der `Route` (`null`, ein Ressourcenname, `filter`, `formate` oder `fehler`) und den Inhalt als `Hilfe`-Array.

**Was die Funktion macht:** **`handle()`**:
1. Thema `null` → `HelpBuilder::gesamt()`, Ressource → `ressource()`, `filter`, `formate` oder `fehler` → die gleichnamige Methode. Unbekannt → 404 mit der Liste der Themen.
2. Bei `?format=text` oder `Accept: text/plain` macht der `TextRenderer` daraus Text, der als `text/plain; charset=utf-8` zurückgeht, sonst `Response::json()`.

Weil der Inhalt ein Array ist, gibt es ihn nur einmal und trotzdem in mehreren Formen: als JSON, als Text und in `bin/` für `--hilfe`.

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

**Welche Werte er verwendet:** die Schemas über die `DriverFactory`, die Formate über die `CodecRegistry`, die Ressourcen aus der Config und die `basisUrl` für Links. Heraus kommt immer eine `Hilfe`.

**Was die Funktionen machen:**

- **`gesamt()`**: alle Ressourcen mit Adresse und Beschreibung, dazu die Hilfe-Befehle. Ab S4 nur die Ressourcen, die `sichtbar()` erlaubt.
- **`ressource('fahrzeuge')`**:
  - eine Tabelle der Felder mit Name, Typ, Pflicht, Grenzen und Verweis
  - die erlaubten Methoden (`ActionGuard::allow()`)
  - die `beispiele()`
- **`filter()`**: Filter, `*`, Sortierung, `limit`/`offset`, ab P3 die Operatoren.
- **`formate()`**: jeder Codec mit MIME-Type und ob er liest und schreibt. Dazu die Codecs, die fehlen, und warum (aus `PluginFinder::pruefen()`).
- **`fehler()`**: jeder Statuscode mit Bedeutung und typischer Ursache, z. B. 409 „wird noch verwendet“.
- **`link('filter')`** → `http://localhost/MyEndPoint/api.php/_hilfe/filter`. Den Link setzt der `ErrorHandler` als `hilfe` in Fehlermeldungen.
- **`beispiele()`** baut aus den echten Feldern ein `curl`-Beispiel mit allen Pflichtfeldern und einem passenden Wert je Typ:
  - `int`: die kleinste erlaubte Zahl bzw. 1
  - `string`: `"Text"`
  - ENUM: der erste Wert
  - Datum: heute
- **`sichtbar()`** (S4): Hat die Rolle für diese Ressource irgendein Recht?

### `TextRenderer` — `src/Help/TextRenderer.php` 🧱 P3

**Aufgabe:** macht aus einer `Hilfe` lesbaren Text (`text/plain`). Wird auch von `bin/` für `--hilfe` genutzt.

| Methode | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `render` | `Hilfe $hilfe` | `string` | Titel, Abschnitte, Tabellen, Beispiele |

| Intern (private) | Parameter | Rückgabe | Aufgabe |
|---|---|---|---|
| `tabelle` | `list<array<string, string>> $zeilen` | `string` | Spalten ausrichten (`mb_strwidth()` wegen der Umlaute) |
| `umbrechen` | `string $text, int $breite = 78` | `string` | Fließtext umbrechen |

**Welche Werte er verwendet:** eine `Hilfe` hinein, Text heraus.

**Was die Funktionen machen:**

- **`render()`** schreibt den Titel mit `=` unterstrichen und jeden Abschnitt mit `-`. Fließtext geht durch `umbrechen()`, Tabellen durch `tabelle()`, Beispiele werden eingerückt.
- **`tabelle()`** macht jede Spalte so breit wie ihr längster Eintrag. Gemessen wird mit `mb_strwidth()`, denn `strlen('Größe')` ist 7 (Bytes), die Breite auf dem Bildschirm aber 5.
- **`umbrechen()`** bricht bei 78 Zeichen um, damit der Text in ein Terminal mit 80 Spalten passt. PHPs `wordwrap()` zählt Bytes, deshalb gibt es eine eigene Funktion.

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

**Welche Werte er verwendet:** Aus den Schemas wird ein verschachteltes Array im Aufbau von OpenAPI 3.0.3. Heute schreibt man `openapi.yaml` von Hand, danach entsteht es aus der Datenbank und stimmt immer.

**Was die Funktionen machen:**

- **`build()`** setzt das Dokument zusammen:
  - `info`
  - `servers` mit der `basisUrl`
  - `paths` aus `pfade()` für jede Ressource
  - `components.schemas` mit einem Schema pro Ressource
  - `sicherheit()`
- **`pfade()`**: `/fahrzeuge` mit `get` (Liste; Parameter `limit`, `offset`, `sort` und ein Filter je Feld) und `post`. `/fahrzeuge/{id}` mit `get`, `put`, `patch` und `delete`. Ab P3 nur die Methoden, die `aktionen` erlaubt.
- **`schemaFuerFeld()`**:
  - `int` → `type: integer` mit `minimum`/`maximum`
  - `float` → `number`
  - `decimal(6,2)` → `type: string` mit `pattern: '^-?\d{1,4}(\.\d{1,2})?$'`
  - `datetime` → `type: string` mit `format: date` bzw. `date-time`
  - `werte` → `enum`, `laenge` → `maxLength`
  - `null` → `nullable: true`, `auto` → `readOnly: true`

  Pflichtfelder kommen in die Liste `required`.
- **`sicherheit()`**: Ist die Anmeldung aktiv, kommt ein `securitySchemes`-Eintrag `Token` (`type: http, scheme: bearer`) dazu. Swagger UI zeigt dann den Knopf „Authorize“.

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

**Welche Werte er verwendet:**
- `inhalt` ist ein kleines Array, heute `['k' => 7, 'n' => 'anna']` (Konto-ID und Name). `create()` ergänzt `exp`, die Ablaufzeit als Unix-Zeit.
- `secret` ist der Text aus `TOKEN_SECRET` (mindestens 32 Zeichen), `gueltigkeit` sind Sekunden.
- `jetzt` ist die aktuelle Unix-Zeit oder `null` für `time()`. Damit kann ein Test die Zeit vorgeben, wie mit einer `Clock` in Java.

**Was die Funktionen machen:**

- **`create()`**:
  1. `exp = jetzt + gueltigkeit`.
  2. Inhalt als JSON → Base64url: `{"k":7,"n":"anna","exp":1796400000}` → `eyJrIjo3LCJuIjoiYW5uYSIsImV4cCI6MTc5NjQwMDAwMH0`.
  3. `signatur()` über `mep1.` + diesen Text.
  4. Zusammensetzen: `mep1.eyJrIjo3…MH0.<signatur>`. Zurück kommen `token` und `gueltigBis` (`1796400000`, das ist der 04.12.2026, 17:00 Uhr).

  Der Inhalt ist nur kodiert, **nicht** verschlüsselt: Jeder kann ihn lesen. Deshalb steht nichts Geheimes darin. Die Signatur sorgt dafür, dass niemand ihn ändern kann, ohne das Secret zu kennen.
- **`verify()`** gibt den Inhalt zurück oder `null`:
  1. Beginnt der Token mit `mep1.` und hat er genau zwei Punkte? Sonst `null`.
  2. Die Signatur neu berechnen und mit `hash_equals()` vergleichen. Das braucht immer gleich lange, egal an welcher Stelle sich die Texte unterscheiden. Ein Angreifer kann die richtige Signatur so nicht Zeichen für Zeichen erraten.
  3. Base64url und JSON dekodieren.
  4. Ist `exp` eine Zahl und nicht abgelaufen?

  Dass `verify()` `null` liefert und nicht wirft, ist Absicht: Ein abgelaufener Token ist normal. Was daraus wird (401), entscheidet der `TokenWaechter`.
- **`signatur()`**: HMAC-SHA256 mit dem Secret, als Base64url. Der Präfix `mep1.` wird mit signiert, damit ein Token eines späteren Formats (`mep2.`) nicht als `mep1.` durchgeht.
- **`base64url()`**: Base64 mit `-` und `_` statt `+` und `/`, ohne `=` am Ende. So passt der Token ohne Umkodieren in Header und URLs.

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

**Welche Werte sie verwendet:**
- `PDO`: die Verbindung `login`.
- `einstellung`: Tabelle und Spaltennamen aus `sicherheit.login`, z. B. `id => IID`, `name => username`, `email => useremail`, `passwort => password`.
- `login` und `passwort`: Texte aus der Anfrage.

Zurück kommt ein `Konto` (`['id' => 7, 'name' => 'anna', 'email' => 'anna@example.org']`) oder `null`. Der Hash ist **nie** im Ergebnis.

**Was die Funktionen machen:**

- **`check()`**:
  1. Eine Abfrage sucht E-Mail **oder** Benutzername: ``WHERE `useremail` = ? OR `username` = ? ORDER BY `useremail` = ? DESC LIMIT 1``. Lautet eine E-Mail zufällig wie ein anderer Benutzername, gewinnt die E-Mail.
  2. Nichts gefunden: trotzdem einmal `password_verify()` gegen `DUMMY_HASH`, dann `null`. So dauert „Konto gibt es nicht“ genauso lange wie „Passwort falsch“, und niemand kann ausprobieren, welche Konten es gibt.
  3. `password_verify($passwort, $hash)` ist falsch: Ist der gespeicherte Wert gar kein Hash (`password_get_info()` kennt den Algorithmus nicht), kommt `KlartextPasswort`, sonst `null`.
  4. Richtig: den Hash aus dem Ergebnis entfernen und das Konto zurückgeben.
- **`find($id)`** sucht das Konto über die ID. Der `TokenWaechter` ruft das bei jedem Request auf: Ein gelöschtes Konto verliert den Zugang sofort, auch wenn der Token noch gültig ist.
- **`q()`** setzt Tabellen- und Spaltennamen in Backticks, wie `PdoDriver::bezeichner()`.

#### `KlartextPasswort` — `src/Security/KlartextPasswort.php` ✅

**Aufgabe:** Ausnahme, wenn in der Login-Tabelle ein Passwort im Klartext statt als Hash steht. Wird zu 401, mit Hinweis auf `bin/passwort-hash.php` bei `debug`.
**Erbt von:** `RuntimeException`. Hat keine eigenen Methoden.

**Welche Werte sie verwendet:** nur die Meldung. Sie entsteht, wenn in der Spalte `password` z. B. `geheim` steht statt `$2y$10$…`.

**Was mit ihr passiert:** Der `LoginController` antwortet mit 401, genau wie bei einem falschen Passwort. Nur bei `debug` steht der Hinweis auf `php bin/passwort-hash.php` dabei. So hilft sie beim Einrichten und verrät im Betrieb nichts.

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

**Welche Werte es verwendet:**
- **Konstruktor:** `einstellung` ist der eigene Teil der Config, beim `token` z. B. `header`, `token` und `login`. Dazu kommt der `ConnectionManager`.
- **`pruefen()`:** bekommt `Request` und `Kontext` und gibt nichts zurück. Bestanden heißt: keine Ausnahme.
- **`braucht()` und `liefert()`:** Listen von Fähigkeiten als Text, z. B. `identitaet`. Damit bringt der `SecurityCore` die Wächter in die richtige Reihenfolge.
- **Statische Methoden:** `typ()`, `verfuegbar()`, `braucht()` und `liefert()` lassen sich abfragen, bevor ein Objekt existiert.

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

**Welche Werte er verwendet:**
- `sicherheit` aus der Config: ob sie aktiv ist, die globalen Wächter und deren Einstellungen.
- die Wächter jeder Ressource (`ressourcen.<name>.waechter`)
- eine Map Typ → Wächter-Objekt, damit jeder Wächter pro Request nur einmal entsteht

**Was die Funktionen machen:**

- **`noetig()`** ist statisch und billig: Ist die Sicherheit global aktiv, oder hat die Ressource eigene Wächter? Bei `false` lädt der Kernel keine einzige Sicherheitsklasse.
- **`pruefen($request, $route)`**:
  1. `OPTIONS` und `POST /_login` sind immer offen → `Kontext::anonym()`.
  2. Einen Kontext mit Ressource und Aktion anlegen (`ActionGuard::aktion()`).
  3. `wirksam()` → `reihenfolge()` → für jeden Typ `waechter($typ)->pruefen()`. Der erste Wächter, der ablehnt, wirft, und die übrigen laufen gar nicht erst (fail closed).
  4. Den Kontext zurückgeben.
- **`wirksam('fahrzeughalter')`**: globale Wächter ∪ Wächter der Ressource, ohne doppelte. Aus `['https', 'token']` und `['ip']` wird `['https', 'token', 'ip']` (Variante C). Bei `_hilfe/fahrzeughalter` gelten dieselben.
- **`bestehtAuch()`** prüft für die Gesamthilfe die zusätzlichen Wächter einer Ressource an einer Kopie des Kontexts. Ein `HttpFehler` wird zu `false`. So listet die Hilfe nur Ressourcen, an die der Aufrufer auch herankäme.
- **`reihenfolge(['rollen', 'token'])`** → `['token', 'rollen']`, denn `rollen` braucht `identitaet` und `token` liefert sie. Sonst bleibt die Reihenfolge der Config. Braucht ein Wächter etwas, das keiner liefert → `ConfigFehler` „Wächter "rollen" braucht "identitaet", aber kein Wächter liefert es.“
- **`waechter($typ)`** holt die Klasse über den `PluginFinder` und erzeugt sie mit `(einstellung[typ] ?? [], verbindungen)`. Unbekannter oder nicht verfügbarer Typ → `ConfigFehler`. Ein konfigurierter Wächter, der nicht geladen werden kann, darf **nie** still übersprungen werden.

#### `Kontext` — `src/Security/Kontext.php` ✅ P2-Teil (`anonym`, `principal`, `anmelden`, `verbindung`, `verbindungSetzen`), Rest ➕ S1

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

**Welche Werte er verwendet:** Anders als `Request` und `Route` ist der Kontext **veränderbar**, weil die Wächter ihn nacheinander füllen: Der eine trägt die Identität ein, der nächste die Rechte. `rechte` ist eine Map Ressource → Buchstaben wie beim `ActionGuard`, z. B. `['fahrzeuge' => 'r', 'treibstoffe' => 'r']`.

**Was die Funktionen machen:**

- **`anonym()`**: Kontext ohne Identität, mit Ressource und Aktion. Ohne SecurityCore ist das der einzige Kontext.
- **`anmelden($principal)`** setzt die Identität genau einmal. Kommt ein zweiter, **anderer** Principal (z. B. Kundenschlüssel und Token nennen verschiedene Personen), gibt es eine `LogicException`. Die Identität wird nie still überschrieben.
- **`verbindungSetzen('kunde_mueller')`** (S3b) trägt den **Namen** einer Verbindung aus der Config ein, nie einen Host oder DSN. Wohin die Daten gehen, legt also immer der Betreiber fest, nie der Client.
- **`rechteSetzen()`**: vom `RollenWaechter` (S4).
- **`darf('fahrzeuge', 'u')`**: ohne Rollen-Wächter immer `true`, sonst kommt `u` in `rechte['fahrzeuge']` vor?
- **`sieht()`**: ohne Rollen immer `true`, sonst sind die Rechte für die Ressource nicht leer?

#### `Principal` — `src/Security/Principal.php` ✅ P2-Teil (`anonym`, `ausKonto`, `istAnonym`), `ausKunde` und `rolle` ➕ S3/S4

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

**Welche Werte er verwendet:** nur `readonly`-Eigenschaften, ein Werteobjekt wie ein Java-`record`. `art` sagt, woher die Identität kommt:

| `art` | entsteht durch | `id` | `email` | `rolle` |
|---|---|---|---|---|
| `anonym` | `anonym()` | `null` | `null` | `null` |
| `konto` | `ausKonto(['id' => 7, 'name' => 'anna', 'email' => 'anna@example.org'])` | `7` | `anna@example.org` | ab S4 |
| `kunde` | `ausKunde('mueller', ['rolle' => 'lesen', …])` | `'mueller'` | `null` | `lesen` |

**Was die Funktion macht:** **`istAnonym()`** ist `art === 'anonym'`. Die Übersicht zeigt bei einem angemeldeten Principal `angemeldet: {name, email}`.

### Wächter-Bausteine

Alle liegen in `src/Security/`, enden auf `…Waechter.php` und setzen `Waechter` um.

| Datei | Status | `typ()` | braucht | liefert | Einstellung | `pruefen()` | Ablehnung |
|---|---|---|---|---|---|---|---|
| `TokenWaechter.php` | ✅ P2 (aus `angemeldetesKonto()`, vom Kernel direkt aufgerufen), ab S1 Baustein | `token` | – | `identitaet` | `header`, `token`, `login` | Header lesen, Präfix abschneiden (Groß-/Kleinschreibung egal), `Token::verify()`, Konto per `Login::find()` (S5: Kunde aus der Config), `Kontext::anmelden()` | 401 mit Hinweis auf `POST /_login` |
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

**Was die Wächter in `pruefen()` machen:**

- **`TokenWaechter`**:
  1. `tokenLesen()` holt den Header (Standard: `Authorization`) und schneidet `Bearer ` ab, egal wie geschrieben. Kein Token → 401.
  2. `Token::verify()` → `null` → 401 „Nicht angemeldet oder Anmeldung abgelaufen. Zuerst POST api.php/_login …“.
  3. `Login::find()` mit `k` aus dem Token. Konto gelöscht → 401.
  4. `Principal::ausKonto()` und `Kontext::anmelden()`.
- **`KundenschluesselWaechter`**:
  1. Vom Schlüssel aus dem Header wird der SHA-256 gebildet.
  2. `kundeFinden()` vergleicht ihn mit `hash_equals()` gegen **jeden** Kunden und hört beim Treffer nicht auf. So dauert die Prüfung immer gleich lang, egal welcher Kunde passt.
  3. In der `.env` steht nur der Hash (`KEY_MUELLER_HASH`). Wird sie gestohlen, ist der Schlüssel selbst trotzdem nicht bekannt.
  4. Kunde nicht `aktiv` → 401.
  5. Sonst `Principal::ausKunde()`, ab S3b `verbindungSetzen()`.
- **`RollenWaechter`**: `recht()` rechnet `(rollen[rolle][ressource] ?? rollen[rolle]['*'] ?? '') ∩ aktionen`, also nur die Buchstaben, die in beiden stehen. Beispiel: Rolle `lesen` hat `['*' => 'r']`, `fahrzeuge` erlaubt `crud` → Recht `r`. Leeres Recht → 404, als gäbe es die Ressource nicht. Aktion fehlt → 403. Die Rechte **aller** Ressourcen kommen in den Kontext, für den Filter der Hilfe.
- **`IpWaechter`**: `clientIp()` nimmt `REMOTE_ADDR`. Nur wenn die Anfrage von einem vertrauenswürdigen Proxy kommt, gilt der Eintrag, den dieser Proxy an `X-Forwarded-For` angehängt hat, sonst könnte jeder den Header fälschen. `imNetz('192.168.5.7', '192.168.0.0/16')` vergleicht die ersten 16 Bits, mit `inet_pton()` für IPv4 und IPv6 gleich. Nicht erlaubt → 403.
- **`HttpsWaechter`**: `Request::https` ist falsch, und kein vertrauenswürdiger Proxy meldet `X-Forwarded-Proto: https` → 403. Kein Umleiten auf HTTPS: Ein Client hätte Passwort oder Token dann schon unverschlüsselt geschickt.
- **`NurLesenWaechter`**: alles außer `GET`, `HEAD` und `OPTIONS` → 403.
- **`RequestLimitWaechter`**: `zaehlerSchluessel()` ergibt z. B. `mep:limit:mueller:29940000` (Kunde bzw. IP + Minute seit 1970). `apcu_inc()` zählt mit 60 Sekunden Lebensdauer. Mehr als `proMinute` → 429, `Retry-After` sind die Sekunden bis zur nächsten Minute. APCu liegt im Speicher **eines** Servers, bei mehreren Servern zählt jeder für sich.
- **`AuditWaechter`**: merkt sich in `pruefen()` nur Schreibzugriffe (`c`, `u`, `d`). Geschrieben wird erst nach einer erfolgreichen Antwort, z. B. `2026-12-04T10:15:00+01:00 kunde=mueller aktion=u ressource=fahrzeuge id=43`. Dafür braucht es die Schnittstelle `NachDerAntwort` (siehe [Entscheidungen](#20-entscheidungen)).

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

**Welche Werte sie verwendet:** `$argv` ist eine Liste von Texten wie `String[] args` in Javas `main()`, nur steht in `$argv[0]` der Name des Skripts. Optionen werden zu einer Map Name → Text oder `true`.

**Was die Funktionen machen:**

- **`nurKommandozeile()`**: Ist `PHP_SAPI` nicht `cli`, antwortet sie mit 404 und beendet das Skript. Das schützt, falls `bin/` trotz `.htaccess` über das Web erreichbar ist.
- **`hilfeGewuenscht()`**: Steht `--hilfe`, `--help` oder `-h` in `$argv`?
- **`optionen()`**: `['bin/umziehen.php', 'fahrzeuge', '--nach=archiv', '--probelauf']` → `['nach' => 'archiv', 'probelauf' => true]`.
- **`argumente()`**: aus demselben Beispiel `['fahrzeuge']`.
- **`ausgeben()`** schreibt nach STDOUT, **`fehler()`** nach STDERR und beendet mit dem Exit-Code. Der Rückgabetyp `never` heißt: Die Funktion kehrt nie zurück. Getrennte Kanäle, damit `php bin/passwort-hash.php > hash.txt` nur das Ergebnis in die Datei schreibt und Fragen und Fehler trotzdem im Terminal erscheinen.
- **`verdecktLesen()`** schaltet unter Linux und macOS mit `stty -echo` die Anzeige aus, liest eine Zeile und schaltet sie wieder ein. Unter Windows gibt es kein `stty`, dort bleibt die Eingabe sichtbar.

### Werkzeuge

| Datei | Status | Aufruf | Aufgabe | nutzt | Exit-Code |
|---|---|---|---|---|---|
| `bin/passwort-hash.php` | ✅ (P4: nutzt `Konsole`) | `php bin/passwort-hash.php` | fragt ein Passwort verdeckt ab und gibt den Hash für die Login-Tabelle aus | `password_hash()` | 0, bei leerer oder abweichender Eingabe 1 |
| `bin/hilfe.php` | 🧱 P4 | `php bin/hilfe.php` | listet alle Werkzeuge mit einer Zeile Beschreibung | `Konsole`, `TextRenderer` | 0 |
| `bin/config-pruefen.php` | 🧱 P4 | `php bin/config-pruefen.php [--verbindungen]` | Config laden und prüfen, Bausteine prüfen (`PluginFinder::pruefen()`). Mit `--verbindungen` jede Verbindung testweise aufbauen. Warnt, wenn der SecurityCore aus ist und die API nicht nur auf localhost läuft | `ConfigLoader`, `ConfigValidator`, `PluginFinder`, `ConnectionManager` | 0 = in Ordnung, 1 = Fehler |
| `bin/schema-aktualisieren.php` | 🧱 P2 | `php bin/schema-aktualisieren.php` | `SchemaCache::leeren()`, dann das Schema aller Ressourcen neu lesen. Gibt Ressource und Anzahl der Felder aus | `SchemaCache`, `DriverFactory` | 0, bei Datenbankfehler 1 |
| `bin/bausteine-aktualisieren.php` | ✅ (Codec und Waechter, sobald es ihre Interfaces gibt) | `php bin/bausteine-aktualisieren.php` | `PluginFinder::neuSuchen()` für Connector, Codec und Waechter. Zeigt gefundene und fehlende Bausteine, weist bei OPcache auf den Neustart hin | `PluginFinder` | 0 |
| `bin/schluessel-erzeugen.php` | ➕ S3 | `php bin/schluessel-erzeugen.php <kunde>` | 32 Byte Zufall als Hex, **einmal** anzeigen, dazu die `.env`-Zeile `KEY_<KUNDE>_HASH=<sha256>` und die Zeile für `kunden` in der Config | `Konsole` | 0, ohne Kundennamen 1 |
| `bin/klassen-erzeugen.php` | 🧱 P4 | `php bin/klassen-erzeugen.php [--probelauf]` | pro Ressource eine Klasse, die von `Record` erbt, mit typisierten Gettern und Settern, nach `src/Model/` | `DriverFactory`, `Record` | 0 |
| `bin/umziehen.php` | 🧱 P4 | `php bin/umziehen.php <ressource> --nach=<verbindung> [--probelauf]` | liest seitenweise über den Quell-Treiber und schreibt über den Ziel-Treiber. Prüft vorher, ob die Felder passen | `DriverFactory`, `Query` | 0, bei Fehler 1 |

**Was die Werkzeuge Schritt für Schritt machen:**

- **`passwort-hash.php`**:
  1. Passwort zweimal verdeckt abfragen. Leer oder verschieden → Exit-Code 1.
  2. `password_hash($passwort, PASSWORD_DEFAULT)` ausgeben, z. B. `$2y$10$…`. Diesen Text trägt man in die Spalte `password` ein.
- **`config-pruefen.php`**:
  1. Config laden und mit `ConfigValidator` prüfen.
  2. Mit `PluginFinder::pruefen()` die Bausteine prüfen.
  3. Mit `--verbindungen` jede Verbindung einmal aufbauen.
  4. Jedes Problem in einer Zeile ausgeben, am Ende Exit-Code 0 oder 1. So lässt es sich auch in einem Skript vor dem Deployment nutzen.
- **`schema-aktualisieren.php`**: `SchemaCache::leeren()`, dann `DriverFactory::schemaAlle()`, und für jede Ressource eine Zeile wie `fahrzeuge: 7 Felder`.
- **`bausteine-aktualisieren.php`**: `neuSuchen()` für `Connector`, `Codec` und `Waechter`. Für jeden Baustein eine Zeile mit ✅ oder dem Grund, warum er fehlt.
- **`schluessel-erzeugen.php mueller`**:
  1. `bin2hex(random_bytes(32))` ergibt 64 Hex-Zeichen. Der Schlüssel wird genau **einmal** angezeigt.
  2. Dazu kommen die Zeile `KEY_MUELLER_HASH=<sha256>` für die `.env` und der Eintrag für `kunden` in der Config. Gespeichert wird nur der Hash.
- **`klassen-erzeugen.php`**: Für jede Ressource schreibt es eine Klasse nach `src/Model/`. Sie erbt von `Record`, hat Getter und Setter mit den Typen aus dem Schema (`getLeistung(): int`) und PHPDoc mit den Grenzen. Mit `--probelauf` zeigt es nur, was es schreiben würde.
- **`umziehen.php fahrzeuge --nach=archiv`**:
  1. Prüfen, ob es im Ziel dieselben Felder mit passenden Typen gibt.
  2. Seitenweise mit `find(new Query(…, limit: 500, offset: …))` vom Quell-Treiber lesen.
  3. Mit `create()` in den Ziel-Treiber schreiben, wenn möglich in einer Transaktion pro Seite.
  4. Mit `--probelauf` nur zählen.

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
| `composer.json` | PSR-4-Autoloading | ✅. P3/P4: `suggest` für `symfony/yaml` und `phpoffice/phpspreadsheet`, `require-dev` für `phpunit/phpunit` ✅ |
| `Aufgabe.md` | ursprüngliche Aufgabenstellung | bleibt |
| `api_outerlayer/DataSource.php` | erster Entwurf einer Datenquelle | P2: löschen, die Idee steckt jetzt in `Driver` |

### Tests — `tests/` ✅ begonnen

Mit PHPUnit (`require-dev` in `composer.json`, Konfiguration in `phpunit.xml.dist`), je eine Testklasse pro Klasse, Namespace `Gateway\Tests\` → `tests/`. Aufruf: `composer install`, dann `composer test`. Tests brauchen keinen Webserver, weil `Request` und `Response` keine Superglobals mehr anfassen.

| Testklasse | prüft | Hinweis |
|---|---|---|
| `TypeCasterTest` | alle Typen, Grenzen, Dezimalkomma, Datumsformate, Fehlermeldungen | ✅ `tests/Mapping/TypeCasterTest.php` |
| `TokenTest` | Erzeugen, Prüfen, manipuliert, abgelaufen, falsches Secret | ✅ `tests/Security/TokenTest.php` |
| `ConfigValidatorTest` | jede Regel mit einer passenden falschen Config | ✅ `tests/Config/ConfigValidatorTest.php` |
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
| `bin/baustein-aktualisieren.php` | heißt im README und HANDBUCH `bausteine-aktualisieren.php` | ✅ umbenannt | P4 |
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
| Dekodierter Body | steht im `Request` (`zeilen`, gesetzt mit `mitZeilen()`) | der Kernel braucht ihn für `_method`, die Controller für die Daten. So wird er nur einmal dekodiert |
| Verweis-Prüfung | `Driver::count()` statt `get()` | ein Fremdschlüssel darf auch auf eine andere eindeutige Spalte als den Primärschlüssel zeigen |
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

## 20. Entscheidungen

Entschieden am 18.12.2026. Umgesetzt wird jeweils in der genannten Phase.

| Frage | Entscheidung | Umsetzung |
|---|---|---|
| Treiber fest in der `DriverFactory` oder als Baustein über den `PluginFinder`? | **fest** in `DriverFactory::TREIBER`. Es gibt nur drei Treiber, ein neues Backend braucht ohnehin Connector **und** Treiber, und die Konstruktoren der Treiber sind verschieden. Später ist `Driver::typ()` + `PluginFinder` nachrüstbar | P2 ✅ |
| Wie protokolliert `audit` erst **nach** dem erfolgreichen Schreiben? Wächter prüfen vorher | zweites, optionales Interface `NachDerAntwort` mit `danach(Request $request, Kontext $kontext, Response $antwort): void`, das der Kernel nach dem Controller aufruft (wie `afterCompletion` eines `HandlerInterceptor` in Spring) | S6 |
| Wohin schreibt `bin/klassen-erzeugen.php`? | `src/Model/` (Namespace `Gateway\Model`), mit Kopfkommentar „erzeugt, nicht von Hand ändern“. Der Autoloader braucht dafür keine Änderung | P4 |
| Tests mit PHPUnit über Composer? | **ja**, `phpunit/phpunit` als `require-dev`, Tests unter `tests/`. Für den Betrieb in XAMPP bleibt Composer unnötig | ab sofort |

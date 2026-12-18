<?php
declare(strict_types=1);

/* ════════════════════════════════════════════════════════════════
 *  Fahrzeugverwaltung – universelle REST-API
 * ════════════════════════════════════════════════════════════════
 *  Jede Ressource aus config/gateway.php kann per HTTP gelesen, angelegt,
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
 *  Anmeldung (wenn sicherheit.aktiv in config/gateway.php):
 *    POST api.php/_login  mit login (Benutzername oder E-Mail) und passwort → Token
 *    danach jede Anfrage mit dem Header  Authorization: Bearer <token>
 *
 *  Antwort JSON (?format= bzw. Accept wählt, sobald es weitere Formate gibt).
 *  Bei Fehlern: {"fehler": "...", "details": [...]}
 *  Voraussetzung: PHP 8.1 oder neuer (8.2 empfohlen).
 * ════════════════════════════════════════════════════════════════ */


/* ── EINSTIEG ─────────────────────────────────────────────────────
 *  Die Arbeit machen seit Phase 2 die Klassen in src/ (KLASSENPLAN.md). Der Kernel
 *  (src/Http/Kernel.php) baut die Dienste zusammen und führt den Ablauf aus, die
 *  Controller in src/Http/Controller bearbeiten die Anfrage. Hier bleibt nur der Einstieg,
 *  damit api.php/<ressource>/<id>, die Formulare und client/index.php unverändert funktionieren.
 */

// 1) Klassen laden. PSR-4: Gateway\Http\Kernel → src/Http/Kernel.php.
//    Mit Composer übernimmt vendor/autoload.php das, ohne Composer der kleine Lader hier.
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

use Gateway\Http\ErrorHandler;
use Gateway\Http\Kernel;

// 2) Fehler abfangen, auch Warnungen und alles, was vor dem Kernel schiefgeht.
//    Bis die Config gelesen ist, gilt debug = aus. Der Kernel registriert danach den echten Wert.
(new ErrorHandler(false))->registrieren();

// 3) + 4) Kernel mit dem Projektordner, Anfrage bearbeiten, Antwort ausgeben.
//    Die Antwort ist die einzige Ausgabe der ganzen Datei.
(new Kernel(__DIR__))->handle()->senden();

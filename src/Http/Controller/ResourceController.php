<?php
declare(strict_types=1);

namespace Gateway\Http\Controller;

use Gateway\Codec\Codec;
use Gateway\Codec\CodecRegistry;
use Gateway\Driver\Driver;
use Gateway\Driver\DriverFactory;
use Gateway\Http\HttpFehler;
use Gateway\Http\Request;
use Gateway\Http\Response;
use Gateway\Http\Route;
use Gateway\Mapping\FieldMapper;
use Gateway\Mapping\ReferenceChecker;
use Gateway\Query\QueryParser;
use Gateway\Security\Kontext;

/**
 * CRUD einer Ressource (früher 6f und 6g in api.php). Kennt Treiber, Mapper und Codecs, aber kein SQL.
 * Java-Vergleich: ein @RestController, der nur an Services weitergibt.
 *
 * Innen gibt es nur Zeilen (Arrays). Text gibt es nur am Anfang (der Body, den der Kernel
 * schon dekodiert hat) und am Ende (die Ausgabe des Codecs).
 */
final class ResourceController implements Controller
{
    /**
     * @param array<string, array<string, mixed>> $ressourcen ressourcen aus der Config
     */
    public function __construct(
        private readonly DriverFactory $treiber,
        private readonly CodecRegistry $codecs,
        private readonly QueryParser $parser,
        private readonly ReferenceChecker $verweise,
        private readonly array $ressourcen,
    ) {
    }

    public function handle(Request $request, Route $route, Kontext $kontext): Response
    {
        $ressource = (string) $route->ressource;
        $id        = $route->id;
        $treiber   = $this->treiberFuer($ressource, $kontext);
        $mapper    = $this->mapperFuer($ressource, $treiber);
        $daten     = FieldMapper::ohneSteuerfelder($request->zeilen[0] ?? []);

        // Formulare können die ID nicht in die URL schreiben → sie darf auch als Feld kommen,
        // das wie der Primärschlüssel heißt (z. B. <input type="hidden" name="id" value="5">)
        if ($id === null && in_array($request->methode, ['PUT', 'PATCH', 'DELETE'], true)) {
            foreach ($daten as $name => $wert) {
                if ($mapper->pk() !== null && $mapper->spalte((string) $name) === $mapper->pk()
                    && is_scalar($wert) && trim((string) $wert) !== '') {
                    $id = trim((string) $wert);
                    unset($daten[$name]);
                    break;
                }
            }
        }

        // Antwortformat VOR dem Speichern wählen: Passt keins (406), wird auch nichts geändert
        $ausgabe = $this->ausgabeFormat($request);

        return match ($request->methode) {
            'GET'          => $id === null ? $this->liste($request, $daten, $treiber, $mapper, $ausgabe)
                                           : $this->holen($id, $treiber, $mapper, $ausgabe),
            'POST'         => $id === null ? $this->anlegen($ressource, $request, $daten, $treiber, $mapper, $ausgabe)
                                           : throw new HttpFehler(405, "Zum Anlegen POST an api.php/$ressource senden – ohne ID.",
                                                                  [], ['Allow' => 'GET, PUT, PATCH, DELETE']),
            'PUT', 'PATCH' => $id !== null ? $this->aendern($ressource, $id, $daten, $treiber, $mapper, $ausgabe)
                                           : throw new HttpFehler(400, "ID fehlt, z. B. PUT api.php/$ressource/5"),
            'DELETE'       => $id !== null ? $this->loeschen($ressource, $id, $treiber, $mapper)
                                           : throw new HttpFehler(400, "ID fehlt, z. B. DELETE api.php/$ressource/5"),
            default        => throw new HttpFehler(405, "Methode $request->methode wird nicht unterstützt.",
                                                   [], ['Allow' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS']),
        };
    }

    /** Liste. Query-Parameter (und bei POST mit _method=GET die Formularfelder) sind Filter. */
    private function liste(Request $request, array $daten, Driver $treiber, FieldMapper $mapper, Codec $ausgabe): Response
    {
        $query    = $this->parser->parse(array_merge($daten, FieldMapper::ohneSteuerfelder($request->parameter)), $mapper);
        $ergebnis = $treiber->find($query);

        return $this->antwort(200, $ausgabe, $ausgabe->encodeListe(
            array_map(fn(array $z): array => $mapper->ausgabe($z), $ergebnis['daten']),
            $query->seite($ergebnis['gesamt']),
        ));
    }

    private function holen(string $id, Driver $treiber, FieldMapper $mapper, Codec $ausgabe): Response
    {
        $zeile = $treiber->get($id) ?? throw $this->nichtGefunden($id);

        return $this->antwort(200, $ausgabe, $ausgabe->encodeEinzeln($mapper->ausgabe($zeile)));
    }

    /** 201 mit Location, z. B. Location: http://localhost/MyEndPoint/api.php/fahrzeuge/43 */
    private function anlegen(string $ressource, Request $request, array $daten, Driver $treiber,
                             FieldMapper $mapper, Codec $ausgabe): Response
    {
        $zeile = $mapper->eingabe($daten, true);
        $this->verweise->beimSpeichern($ressource, $zeile);
        $neu   = $mapper->ausgabe($treiber->create($zeile));

        return $this->antwort(201, $ausgabe, $ausgabe->encodeEinzeln($neu))   // 201 = angelegt
            ->mitHeader('Location', $request->basisUrl() . "/$ressource/" . rawurlencode((string) ($neu[$mapper->pk()] ?? '')));
    }

    private function aendern(string $ressource, string $id, array $daten, Driver $treiber,
                             FieldMapper $mapper, Codec $ausgabe): Response
    {
        $treiber->get($id) ?? throw $this->nichtGefunden($id);

        // Viele Clients schicken das ganze Objekt zurück, samt ID. Passt sie, ist das in Ordnung.
        foreach ($daten as $name => $wert) {
            if ($mapper->spalte((string) $name) === $mapper->pk() && is_scalar($wert) && (string) $wert === $id) {
                unset($daten[$name]);
            }
        }
        $zeile = $mapper->eingabe($daten, false);
        if ($zeile === []) {
            throw new HttpFehler(400, 'Keine Felder zum Ändern übergeben.');
        }
        $this->verweise->beimSpeichern($ressource, $zeile);

        return $this->antwort(200, $ausgabe, $ausgabe->encodeEinzeln($mapper->ausgabe($treiber->update($id, $zeile))));
    }

    /** Die Löschmeldung ist kein Datensatz und deshalb immer JSON. */
    private function loeschen(string $ressource, string $id, Driver $treiber, FieldMapper $mapper): Response
    {
        $zeile = $treiber->get($id) ?? throw $this->nichtGefunden($id);
        $this->verweise->beimLoeschen($ressource, $zeile);
        $treiber->delete($id);

        return Response::json(200, [
            'meldung'   => "Datensatz \"$id\" wurde gelöscht.",
            'geloescht' => $mapper->ausgabe($zeile),
        ]);
    }

    /** Verbindung aus dem Kontext (eigene Datenbank pro Kunde, S3b), sonst die der Ressource. */
    private function treiberFuer(string $ressource, Kontext $kontext): Driver
    {
        return $this->treiber->fuer($ressource, $kontext->verbindung());
    }

    private function mapperFuer(string $ressource, Driver $treiber): FieldMapper
    {
        return new FieldMapper($treiber->schema(), $this->ressourcen[$ressource]['felder'] ?? []);
    }

    /** ?format=json gilt genau so (gibt es das Format nicht → 406), sonst der Accept-Header. */
    private function ausgabeFormat(Request $request): Codec
    {
        $format = $request->parameter['format'] ?? '';

        return is_string($format) && trim($format) !== ''
            ? $this->codecs->fuerAusgabe([strtolower(trim($format))])
            : $this->codecs->fuerAusgabe($request->akzeptiert());
    }

    private function antwort(int $status, Codec $codec, string $body): Response
    {
        return Response::roh($status, $body, $codec->mimeTypes()[0] . '; charset=utf-8');
    }

    private function nichtGefunden(string $id): HttpFehler
    {
        return new HttpFehler(404, "Datensatz \"$id\" nicht gefunden.");
    }
}

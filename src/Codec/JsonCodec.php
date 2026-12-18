<?php
declare(strict_types=1);

namespace Gateway\Codec;

use Gateway\Http\HttpFehler;

/**
 * JSON: {"Fahrzeug_Name": "Golf", "Leistung": 110}
 * Die JSON-Typen bleiben beim Lesen erhalten: 3 ist int, "3" ist string, true ist bool.
 */
final class JsonCodec implements Codec
{
    // Dieselben Einstellungen wie Response::json(): lesbare Umlaute, "/" unmaskiert, eingerückt
    private const OPTIONEN = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                           | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    public static function typ(): string
    {
        return 'json';
    }

    public static function verfuegbar(): bool
    {
        return function_exists('json_decode');   // seit PHP 8.0 immer da
    }

    public function mimeTypes(): array
    {
        return ['application/json', 'text/json'];
    }

    public function liest(): bool
    {
        return true;
    }

    public function schreibt(): bool
    {
        return true;
    }

    /**
     * Ein Objekt → eine Zeile. {} und [] → keine Zeile.
     * Eine Liste von Objekten kommt erst mit P3 (mehrere Datensätze auf einmal anlegen).
     */
    public function decode(string $body): array
    {
        $daten = json_decode($body, true);

        // 5, "Golf", null oder [{…}, {…}] sind kein Objekt
        if (!is_array($daten) || ($daten !== [] && array_is_list($daten))) {
            throw new HttpFehler(400, 'Ungültiges JSON. Erwartet wird ein Objekt, z. B. {"name": "Golf"}.');
        }

        return $daten === [] ? [] : [$daten];
    }

    public function encodeListe(array $zeilen, array $seite): string
    {
        return json_encode(['daten' => $zeilen] + $seite, self::OPTIONEN);
    }

    public function encodeEinzeln(array $zeile): string
    {
        return json_encode($zeile, self::OPTIONEN);
    }
}

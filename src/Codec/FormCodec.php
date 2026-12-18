<?php
declare(strict_types=1);

namespace Gateway\Codec;

use LogicException;

/**
 * HTML-Formulare: Fahrzeug_Name=Golf&Leistung=110 → ['Fahrzeug_Name' => 'Golf', 'Leistung' => '110']
 * Alle Werte sind Text, ein leeres Feld ist ''. multipart/form-data hat der Request schon in
 * diese Form gebracht. Achtung: PHP macht aus "." und Leerzeichen in Feldnamen "_".
 *
 * Nur zum Lesen: Formular-kodierte Antworten braucht niemand.
 */
final class FormCodec implements Codec
{
    public static function typ(): string
    {
        return 'formular';
    }

    public static function verfuegbar(): bool
    {
        return true;
    }

    public function mimeTypes(): array
    {
        return ['application/x-www-form-urlencoded', 'multipart/form-data'];
    }

    public function liest(): bool
    {
        return true;
    }

    public function schreibt(): bool
    {
        return false;
    }

    public function decode(string $body): array
    {
        parse_str($body, $daten);

        return $daten === [] ? [] : [$daten];
    }

    /** Wird nie aufgerufen: schreibt() ist false, deshalb wählt die CodecRegistry ihn nie für Antworten. */
    public function encodeListe(array $zeilen, array $seite): string
    {
        throw new LogicException('FormCodec schreibt keine Antworten.');
    }

    public function encodeEinzeln(array $zeile): string
    {
        throw new LogicException('FormCodec schreibt keine Antworten.');
    }
}

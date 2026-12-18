<?php
declare(strict_types=1);

namespace Gateway\Codec;

use Gateway\Http\HttpFehler;

/**
 * Schnittstelle für jedes Format (JSON, Formular, später CSV, XML …).
 * Ein Codec wandelt nur Text in Zeilen und zurück. Die Werte prüft er nicht, das macht der FieldMapper.
 * typ() und verfuegbar() sind static: Der PluginFinder fragt sie an der Klasse ab, ohne Objekt.
 * Java-Vergleich: ein HttpMessageConverter in Spring.
 */
interface Codec
{
    /** Kurzname, auch für ?format=, z. B. 'json'. */
    public static function typ(): string;

    /** Ist die nötige Extension oder Bibliothek da? */
    public static function verfuegbar(): bool;

    /**
     * MIME-Types, die dieser Codec versteht. Der erste ist der Content-Type der Antwort.
     *
     * @return list<string>
     */
    public function mimeTypes(): array;

    /** Als Eingabe nutzbar? */
    public function liest(): bool;

    /** Als Ausgabe nutzbar? */
    public function schreibt(): bool;

    /**
     * Text → Zeilen. Die Werte sind noch ungeprüft und die Namen noch nicht angeglichen:
     * JSON liefert 3 als Zahl, ein Formular '3' als Text. Erst der FieldMapper macht daraus eine Zeile.
     *
     * @return list<array<string, mixed>>
     * @throws HttpFehler 400 bei kaputtem Text
     */
    public function decode(string $body): array;

    /**
     * Eine Liste. JSON mit Hülle {daten, gesamt, limit, offset}, andere Formate nur mit den Zeilen.
     *
     * @param list<array<string, mixed>>                     $zeilen
     * @param array{gesamt: int, limit: int, offset: int}    $seite  von Query::seite()
     */
    public function encodeListe(array $zeilen, array $seite): string;

    /**
     * Ein Datensatz.
     *
     * @param array<string, mixed> $zeile
     */
    public function encodeEinzeln(array $zeile): string;
}

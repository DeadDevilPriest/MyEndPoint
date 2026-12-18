<?php
declare(strict_types=1);

namespace Gateway\Connector;

/**
 * Schnittstelle für jedes Backend. Ein Connector baut nur die Verbindung auf, Abfragen stellt er keine.
 * typ() und verfuegbar() sind static: Der PluginFinder fragt sie an der Klasse ab, ohne Objekt.
 */
interface Connector
{
    /** So heißt er in der Config (treiber), z. B. 'pdo'. */
    public static function typ(): string;

    /** Sind die nötige Extension und Bibliothek da? */
    public static function verfuegbar(): bool;

    /**
     * Baut die Verbindung auf und wirft bei einem Fehler.
     *
     * @param array<string, mixed> $config ein Eintrag aus "verbindungen" (Verbindungsconfig)
     */
    public function verbinden(array $config): object;
}

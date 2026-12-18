<?php
declare(strict_types=1);

namespace Gateway\Connection;

use RuntimeException;

/**
 * Die Datenbank ist nicht erreichbar. Wird im ErrorHandler zu 503.
 * Kennt nur den Namen der Verbindung, nie Host, Benutzer oder Passwort.
 */
final class VerbindungFehlgeschlagen extends RuntimeException
{
    /**
     * @param string $verbindung Name der Verbindung aus der Config, z. B. 'fahrzeuge'
     */
    public function __construct(private readonly string $verbindung)
    {
        parent::__construct("Verbindung \"$verbindung\" fehlgeschlagen.");
    }

    public function verbindung(): string
    {
        return $this->verbindung;
    }
}

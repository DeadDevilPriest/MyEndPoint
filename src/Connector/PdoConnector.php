<?php
declare(strict_types=1);

namespace Gateway\Connector;

use PDO;

/**
 * Verbindung zu MySQL, MariaDB & Co. über PDO (wie eine DataSource in Java).
 */
final class PdoConnector implements Connector
{
    public static function typ(): string
    {
        return 'pdo';
    }

    public static function verfuegbar(): bool
    {
        return extension_loaded('pdo') && PDO::getAvailableDrivers() !== [];
    }

    /**
     * @param array{dsn: string, user?: string, pass?: string} $config
     */
    public function verbinden(array $config): object
    {
        return new PDO((string) $config['dsn'], (string) ($config['user'] ?? ''), (string) ($config['pass'] ?? ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,   // jeder Fehler wird zur PDOException
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,         // Zeile = Map Spalte → Wert
            PDO::ATTR_EMULATE_PREPARES   => false,                    // echte Prepared Statements, Zahlen als int
            PDO::ATTR_PERSISTENT         => false,                    // jeder Request hat seine eigene Verbindung
        ]);
    }
}

<?php
declare(strict_types=1);

namespace Gateway\Tests\Config;

use Gateway\Config\ConfigValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Jede Regel des ConfigValidators mit einer passenden falschen Config.
 * Ausgangspunkt ist immer eine gültige Config, in der genau eine Stelle verändert wird.
 */
final class ConfigValidatorTest extends TestCase
{
    /** @return array<string, mixed> eine gültige Config wie config/gateway.php, mit Anmeldung */
    private static function gueltig(): array
    {
        $db = ['treiber' => 'pdo', 'dsn' => 'mysql:host=127.0.0.1;dbname=fahrzeugverwaltung', 'user' => 'root', 'pass' => ''];

        return [
            'debug'        => false,
            'grenzen'      => ['limitStandard' => 100, 'limitMaximum' => 1000],
            'cors'         => ['erlaubteUrspruenge' => ['http://localhost', 'http://localhost:5173']],
            'verbindungen' => ['fahrzeuge' => $db, 'login' => $db],
            'ressourcen'   => [
                'fahrzeuge'     => ['verbindung' => 'fahrzeuge', 'quelle' => 'fahrzeuge'],
                'fahrzeugtypen' => ['verbindung' => 'fahrzeuge', 'quelle' => 'fahrzeugtypen'],
            ],
            'bausteine'    => ['automatischSuchen' => false, 'abschalten' => [], 'ersetzen' => []],
            'sicherheit'   => [
                'aktiv'  => true,
                'login'  => [
                    'verbindung' => 'login',
                    'tabelle'    => 'benutzer',
                    'spalten'    => ['id' => 'IID', 'name' => 'username', 'email' => 'useremail', 'passwort' => 'password'],
                ],
                'header' => ['name' => 'Authorization', 'praefix' => 'Bearer '],
                'token'  => ['secret' => str_repeat('x', 32), 'gueltigkeit' => 8 * 3600],
            ],
        ];
    }

    public function testGueltigeConfigHatKeineFehler(): void
    {
        self::assertSame([], ConfigValidator::validate(self::gueltig()));
    }

    public function testOhneAnmeldungBrauchtEsKeinSecret(): void
    {
        $config = self::gueltig();
        $config['sicherheit']['aktiv']           = false;
        $config['sicherheit']['token']['secret'] = '';

        self::assertSame([], ConfigValidator::validate($config));
    }

    /**
     * @return array<string, array{callable(array): array, string}>
     *         Änderung an der gültigen Config, Teil der erwarteten Meldung
     */
    public static function falscheConfigs(): array
    {
        return [
            'debug kein bool'        => [fn(array $c) => ['debug' => 'ja'] + $c, 'debug muss true oder false sein'],
            'limit vertauscht'       => [fn(array $c) => array_replace_recursive($c, ['grenzen' => ['limitStandard' => 2000]]), 'limitStandard ≤ limitMaximum'],
            'Ursprung mit /'         => [fn(array $c) => array_replace($c, ['cors' => ['erlaubteUrspruenge' => ['http://localhost/']]]), 'ohne / am Ende'],
            'keine Verbindung'       => [fn(array $c) => array_replace($c, ['verbindungen' => [], 'sicherheit' => ['aktiv' => false]]), 'mindestens eine Verbindung'],
            'Treiber unbekannt'      => [fn(array $c) => array_replace_recursive($c, ['verbindungen' => ['fahrzeuge' => ['treiber' => 'mongo']]]), 'Treiber "mongo" ist nicht verfügbar'],
            'dsn fehlt'              => [fn(array $c) => array_replace_recursive($c, ['verbindungen' => ['fahrzeuge' => ['dsn' => '']]]), 'verbindungen.fahrzeuge: dsn fehlt'],
            'dsn ohne host='         => [fn(array $c) => array_replace_recursive($c, ['verbindungen' => ['fahrzeuge' => ['dsn' => 'mysql:127.0.0.1;dbname=x']]]), 'dsn braucht host='],
            'keine Ressource'        => [fn(array $c) => array_replace($c, ['ressourcen' => []]), 'mindestens eine Ressource'],
            'Name mit _ vorne'       => [fn(array $c) => array_replace_recursive($c, ['ressourcen' => ['_geheim' => ['verbindung' => 'fahrzeuge', 'quelle' => 'x']]]), 'nicht mit _ beginnend'],
            'Name mit Großbuchstabe' => [fn(array $c) => array_replace_recursive($c, ['ressourcen' => ['Fahrzeuge' => ['verbindung' => 'fahrzeuge', 'quelle' => 'x']]]), 'nur aus Kleinbuchstaben'],
            'Verbindung fehlt'       => [fn(array $c) => array_replace_recursive($c, ['ressourcen' => ['fahrzeuge' => ['verbindung' => 'archiv']]]), 'Verbindung "archiv" gibt es nicht'],
            'quelle fehlt'           => [fn(array $c) => array_replace_recursive($c, ['ressourcen' => ['fahrzeuge' => ['quelle' => '']]]), 'quelle (Name der Tabelle) fehlt'],
            'Login-Tabelle frei'     => [fn(array $c) => array_replace_recursive($c, ['ressourcen' => ['konten' => ['verbindung' => 'fahrzeuge', 'quelle' => 'BENUTZER']]]), 'Das ist die Login-Tabelle'],
            'Secret zu kurz'         => [fn(array $c) => array_replace_recursive($c, ['sicherheit' => ['token' => ['secret' => 'kurz']]]), 'kürzer als 32 Zeichen'],
            'Gültigkeit zu kurz'     => [fn(array $c) => array_replace_recursive($c, ['sicherheit' => ['token' => ['gueltigkeit' => 30]]]), 'mindestens 60'],
            'Login-Spalte ungültig'  => [fn(array $c) => array_replace_recursive($c, ['sicherheit' => ['login' => ['spalten' => ['passwort' => 'pass wort']]]]), 'sicherheit.login.spalten.passwort'],
            'ersetzen ohne Klasse'   => [fn(array $c) => array_replace_recursive($c, ['bausteine' => ['ersetzen' => ['pdo' => 'Gateway\\Connector\\GibtsNicht']]]), 'gibt es nicht'],
            'abschalten keine Liste' => [fn(array $c) => array_replace_recursive($c, ['bausteine' => ['abschalten' => 'formular']]), 'bausteine.abschalten muss eine Liste'],
        ];
    }

    /** @param callable(array): array $aendern */
    #[DataProvider('falscheConfigs')]
    public function testFalscheConfigWirdGemeldet(callable $aendern, string $meldungEnthaelt): void
    {
        $fehler = ConfigValidator::validate($aendern(self::gueltig()));

        self::assertNotSame([], $fehler, 'Die falsche Config wurde nicht erkannt.');
        self::assertStringContainsString($meldungEnthaelt, implode("\n", $fehler));
    }

    public function testVerfuegbareTreiberKommenVomAufrufer(): void
    {
        $config = array_replace_recursive(self::gueltig(), ['verbindungen' => ['fahrzeuge' => ['treiber' => 'datei']]]);

        self::assertSame([], ConfigValidator::validate($config, ['pdo', 'datei']));
    }
}

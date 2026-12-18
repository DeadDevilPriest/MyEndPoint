<?php
declare(strict_types=1);

// Liest das Schema aller Ressourcen neu aus der Datenbank und schreibt cache/schema.php.
// Nötig nach jeder Änderung an den Tabellen (neue Spalte, ALTER TABLE …).
//
//   php bin/schema-aktualisieren.php            Cache leeren und neu einlesen
//   php bin/schema-aktualisieren.php --hilfe    diese Hilfe

use Gateway\Config\ConfigLoader;
use Gateway\Config\ConfigValidator;
use Gateway\Connection\ConnectionManager;
use Gateway\Connector\Connector;
use Gateway\Driver\DriverFactory;
use Gateway\Plugin\PluginFinder;
use Gateway\Schema\SchemaCache;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);   // nur für die Kommandozeile, nie über das Web
    exit;
}

if (in_array($argv[1] ?? '', ['--hilfe', '--help', '-h'], true)) {
    echo <<<TEXT
    schema-aktualisieren – Schema-Cache neu einlesen

    AUFRUF
      php bin/schema-aktualisieren.php

    Leert cache/schema.php und liest für jede Ressource aus config/gateway.php
    die Spalten, Typen, Primärschlüssel und Verweise neu aus der Datenbank.
    Aufrufen nach jeder Änderung an den Tabellen, z. B. nach ALTER TABLE.

    TEXT;
    exit(0);
}

$projekt = dirname(__DIR__);
spl_autoload_register(function (string $klasse) use ($projekt): void {
    if (str_starts_with($klasse, 'Gateway\\')) {
        $datei = $projekt . '/src/' . str_replace('\\', '/', substr($klasse, strlen('Gateway\\'))) . '.php';
        if (is_file($datei)) {
            require $datei;
        }
    }
});

try {
    $config = ConfigLoader::load($projekt . '/config');
} catch (Throwable $e) {
    fwrite(STDERR, 'Konfiguration: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
$bausteine = is_array($config['bausteine'] ?? null) ? $config['bausteine'] : [];
$finder    = new PluginFinder($projekt . '/cache', true);   // Werkzeug: immer den aktuellen Stand des Ordners
$eigeneConnectoren = array_filter(is_array($bausteine['ersetzen'] ?? null) ? $bausteine['ersetzen'] : [],
    fn(mixed $klasse): bool => is_string($klasse) && is_subclass_of($klasse, Connector::class));
$treiberVorhanden = array_keys(array_intersect_key(
    $eigeneConnectoren + $finder->finden($projekt . '/src/Connector', Connector::class),
    DriverFactory::TREIBER,
));

$fehler = ConfigValidator::validate($config, $treiberVorhanden);
if ($fehler !== []) {
    fwrite(STDERR, "Konfiguration fehlerhaft:\n  - " . implode("\n  - ", $fehler) . PHP_EOL);
    exit(1);
}

$cache   = new SchemaCache($projekt . '/cache/schema.php', 0);
$treiber = new DriverFactory(
    new ConnectionManager($config['verbindungen'], $finder, $eigeneConnectoren),
    $cache,
    $config['ressourcen'],
);

$cache->leeren();
$ok = true;
foreach ($treiber->ressourcen() as $ressource) {
    try {
        $schema  = $treiber->fuer($ressource)->schema();
        $verweise = count(array_filter($schema['felder'], fn(array $f): bool => $f['verweis'] !== null));
        printf("  %-20s %2d Felder, Primärschlüssel %s, %d Verweise\n",
               $ressource, count($schema['felder']), $schema['pk'] ?? '–', $verweise);
    } catch (Throwable $e) {
        // Nur die Meldung, nie den Stacktrace: darin könnte das Passwort stehen
        fwrite(STDERR, sprintf("  %-20s FEHLER: %s\n", $ressource, $e->getMessage()));
        $ok = false;
    }
}
echo $ok ? "Schema-Cache neu geschrieben: cache/schema.php\n" : "Nicht alle Ressourcen ließen sich lesen.\n";
exit($ok ? 0 : 1);

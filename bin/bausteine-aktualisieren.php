<?php
declare(strict_types=1);

// Sucht alle Bausteine neu (Connectoren, später Codecs und Wächter) und schreibt cache/bausteine-*.php.
// In Produktion (automatischSuchen aus) nötig, sobald eine Baustein-Datei hinzukommt oder sich ändert.
//
//   php bin/bausteine-aktualisieren.php            neu suchen und anzeigen
//   php bin/bausteine-aktualisieren.php --hilfe    diese Hilfe

use Gateway\Plugin\PluginFinder;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);   // nur für die Kommandozeile, nie über das Web
    exit;
}

if (in_array($argv[1] ?? '', ['--hilfe', '--help', '-h'], true)) {
    echo <<<TEXT
    bausteine-aktualisieren – Bausteine neu suchen

    AUFRUF
      php bin/bausteine-aktualisieren.php

    Durchsucht src/Connector (später auch src/Codec und src/Security) und schreibt
    das Ergebnis nach cache/bausteine-*.php. Zeigt für jeden Baustein, ob er benutzt
    wird oder warum nicht (z. B. fehlende PHP-Extension, doppelter Typ).
    In der Entwicklung (API_DEBUG=1) sucht die API von selbst neu, in Produktion nicht.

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

// Ordner → Interface. Codec und Waechter gibt es erst ab Schritt 7 und S1, bis dahin werden sie übersprungen.
$arten = [
    'src/Connector' => 'Gateway\Connector\Connector',
    'src/Codec'     => 'Gateway\Codec\Codec',
    'src/Security'  => 'Gateway\Security\Waechter',
];

$finder = new PluginFinder($projekt . '/cache', true);

foreach ($arten as $ordner => $interface) {
    $kurz = substr($interface, strrpos($interface, '\\') + 1);
    if (!interface_exists($interface)) {
        printf("%s: noch nicht vorhanden (%s/%s.php ist leer oder fehlt), übersprungen\n", $kurz, $ordner, $kurz);
        continue;
    }

    $gefunden  = $finder->neuSuchen($projekt . '/' . $ordner, $interface);
    $meldungen = $finder->pruefen($projekt . '/' . $ordner, $interface);

    printf("%s (%s):\n", $kurz, $ordner);
    foreach ($gefunden as $typ => $klasse) {
        printf("  ✅ %-12s %s\n", $typ, $klasse);
    }
    foreach ($meldungen as $meldung) {
        echo "  ❌ $meldung\n";
    }
    if ($gefunden === [] && $meldungen === []) {
        echo "  (keine Dateien *$kurz.php gefunden)\n";
    }
}

echo "Cache neu geschrieben: cache/bausteine-*.php\n";
// Der Webserver hat seinen eigenen OPcache, die Kommandozeile kann ihn nicht leeren.
// Mit opcache.validate_timestamps=1 (Standard) merkt er die neue Datei nach spätestens 2 Sekunden.
echo "Hinweis: Ist im Webserver opcache.validate_timestamps=0 eingestellt, Apache bzw. PHP-FPM neu starten.\n";
exit(0);

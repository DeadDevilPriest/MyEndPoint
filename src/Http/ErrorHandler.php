<?php
declare(strict_types=1);

namespace Gateway\Http;

use ErrorException;
use Gateway\Config\ConfigFehler;
use Gateway\Connection\VerbindungFehlgeschlagen;
use Throwable;

/**
 * Macht aus jeder Ausnahme eine Response im Format {fehler, details} und loggt sie,
 * ohne Passwörter preiszugeben.
 *
 * Java-Vergleich: ein @ControllerAdvice mit mehreren @ExceptionHandler-Methoden.
 * Ab P3 kommt ?HelpBuilder $hilfe als zweiter Konstruktor-Parameter dazu (für den hilfe-Link).
 */
final class ErrorHandler
{
    /**
     * @param bool $debug true = genaue Meldungen auch bei 500 und 503 in der Antwort
     */
    public function __construct(private readonly bool $debug)
    {
    }

    /**
     * Zwei Netze für Fehler, die nicht im try des Aufrufers passieren:
     * Warnungen werden zu ErrorException, nicht gefangene Ausnahmen zu JSON.
     */
    public function registrieren(): void
    {
        set_error_handler(function (int $nr, string $text, string $datei, int $zeile): bool {
            if (!(error_reporting() & $nr)) {
                return false;   // mit @ unterdrückt
            }
            throw new ErrorException($text, 0, $nr, $datei, $zeile);
        });

        set_exception_handler(function (Throwable $e): void {
            $this->handle($e)->senden();
        });
    }

    /** Von speziell nach allgemein, wie mehrere catch-Blöcke. */
    public function handle(Throwable $e): Response
    {
        $header = [];

        if ($e instanceof HttpFehler) {
            $status  = $e->status();
            $meldung = $e->getMessage();
            $details = $e->details();
            $header  = $e->header();
            // Die ursprüngliche Ausnahme (z. B. die PDOException) nur bei debug zeigen
            if ($this->debug && $e->getPrevious() !== null) {
                $details[] = $e->getPrevious()->getMessage();
            }
        } elseif ($e instanceof ConfigFehler) {
            $status  = 500;
            $meldung = 'Konfiguration fehlerhaft.';
            $details = $e->fehler();
        } elseif ($e instanceof VerbindungFehlgeschlagen) {
            $status  = 503;
            $meldung = 'Datenbank nicht erreichbar.';
            $details = [$e->getMessage()];
        } else {
            // PDOException, die niemand übersetzt hat, und alles andere
            $status  = 500;
            $meldung = 'Interner Serverfehler.';
            $details = [$e->getMessage()];
        }

        // 4xx hat der Client verursacht → nicht ins Server-Log und Details immer zeigen.
        // 5xx → ins Log, Details nur bei debug (im Betrieb erfährt der Client nicht, was schiefging).
        if ($status >= 500) {
            $this->loggen($e);
            if (!$this->debug) {
                $details = [];
            }
        }

        $daten = ['fehler' => $meldung];
        if ($details !== []) {
            $daten['details'] = array_values($details);
        }

        $antwort = Response::json($status, $daten);
        foreach ($header as $name => $wert) {
            $antwort->mitHeader($name, $wert);
        }

        return $antwort;
    }

    /**
     * Klasse, Meldung, Datei und Zeile ins Log (XAMPP: apache/logs/error.log).
     * NIE getTraceAsString(): Unter PHP 8.1 kann im Stacktrace von new PDO(…) das Passwort stehen.
     */
    private function loggen(Throwable $e): void
    {
        $zeile = sprintf('%s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine());
        if ($e->getPrevious() !== null) {
            $vorher = $e->getPrevious();
            $zeile .= sprintf(' (Ursache %s: %s)', $vorher::class, $vorher->getMessage());
        }
        error_log($zeile);
    }
}

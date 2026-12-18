<?php
declare(strict_types=1);

namespace Gateway\Http;

use RuntimeException;
use Throwable;

/**
 * Ausnahme für jede Antwort mit Fehlercode. Ersetzt fehler() aus api.php.
 *
 * Wird tief unten geworfen (z. B. new HttpFehler(400, 'Ungültige Eingaben.', $fehler))
 * und erst im ErrorHandler zur Response. Keine Klasse dazwischen muss wissen, wie man antwortet.
 * Java-Vergleich: wie eine ResponseStatusException in Spring.
 */
final class HttpFehler extends RuntimeException
{
    /**
     * @param int                   $status  HTTP-Status, z. B. 404
     * @param string                $meldung deutscher Satz, steht als "fehler" in der Antwort
     * @param list<string>          $details genauere Angaben, z. B. ein Satz pro falschem Feld
     * @param array<string, string> $header  zusätzliche Header, z. B. ['Allow' => 'GET, OPTIONS']
     * @param Throwable|null        $vorher  ursprüngliche Ausnahme (wie "cause" in Java)
     */
    public function __construct(
        private readonly int $status,
        string $meldung,
        private readonly array $details = [],
        private readonly array $header = [],
        ?Throwable $vorher = null,
    ) {
        parent::__construct($meldung, 0, $vorher);
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return list<string> */
    public function details(): array
    {
        return $this->details;
    }

    /** @return array<string, string> */
    public function header(): array
    {
        return $this->header;
    }
}

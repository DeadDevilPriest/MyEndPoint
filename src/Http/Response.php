<?php
declare(strict_types=1);

namespace Gateway\Http;

/**
 * Sammelt Status, Header und Body und gibt sie am Ende einmal aus.
 *
 * Bis senden() aufgerufen wird, geht nichts an den Client. Deshalb lässt sich jede
 * Antwort im Test prüfen. Java-Vergleich: ResponseEntity in Spring.
 */
final class Response
{
    /** @var array<string, string> Name → Wert */
    private array $header = [];

    private function __construct(
        private readonly int $status,
        private readonly string $body,
    ) {
    }

    /** JSON mit lesbaren Umlauten, unmaskiertem "/" und Einrückung. */
    public static function json(int $status, mixed $daten): self
    {
        $body = json_encode(
            $daten,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );

        return (new self($status, $body))
            ->mitHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /** Antwort ohne Inhalt, z. B. 204 auf OPTIONS. */
    public static function leer(int $status = 204): self
    {
        return new self($status, '');
    }

    /** Fertiger Text mit eigenem Content-Type, z. B. eine CSV-Liste. */
    public static function roh(int $status, string $body, string $mimeType): self
    {
        return (new self($status, $body))->mitHeader('Content-Type', $mimeType);
    }

    /** Setzt einen Header oder ersetzt einen gleichnamigen (Groß-/Kleinschreibung egal). */
    public function mitHeader(string $name, string $wert): self
    {
        foreach (array_keys($this->header) as $vorhanden) {
            if (strcasecmp($vorhanden, $name) === 0) {
                unset($this->header[$vorhanden]);
            }
        }
        $this->header[$name] = $wert;

        return $this;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function headerWert(string $name): ?string
    {
        foreach ($this->header as $vorhanden => $wert) {
            if (strcasecmp($vorhanden, $name) === 0) {
                return $wert;
            }
        }

        return null;
    }

    /** Die einzige Stelle, die http_response_code(), header() und echo aufruft. */
    public function senden(bool $ohneBody = false): void
    {
        http_response_code($this->status);
        if ($this->headerWert('Content-Type') === null) {
            header_remove('Content-Type');   // sonst ergänzt PHP von sich aus text/html
        }
        foreach ($this->header as $name => $wert) {
            header("$name: $wert");
        }
        if (!$ohneBody) {
            echo $this->body;
        }
    }
}

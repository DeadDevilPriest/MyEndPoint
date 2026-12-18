<?php
declare(strict_types=1);

namespace Gateway\Security;

use LogicException;

/**
 * Trägt durch den Request, wer anfragt. Anders als Request und Route ist er veränderbar,
 * weil die Wächter ihn nacheinander füllen (in Spring wäre das der SecurityContext).
 *
 * P2: Der Kernel legt ihn an, der TokenWaechter trägt das Konto ein.
 * Rechte (S4) und die Verbindung des Kunden (S3b) kommen später dazu.
 */
final class Kontext
{
    private ?string $verbindung = null;

    private function __construct(private Principal $principal)
    {
    }

    /** Kontext ohne Identität. Ohne Anmeldung ist das der einzige Kontext. */
    public static function anonym(): self
    {
        return new self(Principal::anonym());
    }

    public function principal(): Principal
    {
        return $this->principal;
    }

    /**
     * Setzt die Identität genau einmal. Ein zweiter, ANDERER Principal ist ein Programmfehler:
     * Die Identität wird nie still überschrieben.
     */
    public function anmelden(Principal $principal): void
    {
        if (!$this->principal->istAnonym() && $this->principal != $principal) {
            throw new LogicException('Kontext: Es ist schon jemand anderes angemeldet.');
        }
        $this->principal = $principal;
    }

    /** Verbindung des Kunden (S3b). null = die Verbindung der Ressource. */
    public function verbindung(): ?string
    {
        return $this->verbindung;
    }

    /** Nur den NAMEN einer Verbindung aus der Config, nie einen Host oder DSN. */
    public function verbindungSetzen(string $name): void
    {
        $this->verbindung = $name;
    }
}

<?php
declare(strict_types=1);

namespace Gateway\Security;

/**
 * Wer anfragt. Werteobjekt wie ein record in Java: nur readonly-Eigenschaften.
 *
 *   anonym  niemand angemeldet (ohne Anmeldung immer)
 *   konto   angemeldet über die Login-Tabelle (TokenWaechter)
 *   kunde   ab S3 (Kundenschlüssel)
 *
 * P2: nur anonym und konto. ausKunde() und rolle kommen mit S3 und S4.
 */
final class Principal
{
    private function __construct(
        public readonly string $art,
        public readonly int|string|null $id,
        public readonly string $name,
        public readonly ?string $email,
    ) {
    }

    public static function anonym(): self
    {
        return new self('anonym', null, '', null);
    }

    /**
     * @param array{id: int|string, name: string, email: ?string} $konto von Login::check() oder Login::find()
     */
    public static function ausKonto(array $konto): self
    {
        return new self('konto', $konto['id'], (string) $konto['name'],
                        isset($konto['email']) ? (string) $konto['email'] : null);
    }

    public function istAnonym(): bool
    {
        return $this->art === 'anonym';
    }
}

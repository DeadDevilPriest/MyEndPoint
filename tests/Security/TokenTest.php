<?php
declare(strict_types=1);

namespace Gateway\Tests\Security;

use Gateway\Security\Token;
use PHPUnit\Framework\TestCase;

/**
 * Token erzeugen und prüfen. Die Zeit wird als $jetzt übergeben, damit der Test nicht von der Uhr abhängt.
 */
final class TokenTest extends TestCase
{
    private const SECRET = 'test-secret-mit-mindestens-32-zeichen-0123';
    private const JETZT  = 1_766_000_000;

    public function testErzeugterTokenIstGueltig(): void
    {
        $ergebnis = Token::create(['k' => 1, 'n' => 'admin'], self::SECRET, 3600, self::JETZT);

        self::assertStringStartsWith(Token::PRAEFIX, $ergebnis['token']);
        self::assertSame(self::JETZT + 3600, $ergebnis['gueltigBis']);
        self::assertSame(
            ['k' => 1, 'n' => 'admin', 'exp' => self::JETZT + 3600],
            Token::verify($ergebnis['token'], self::SECRET, self::JETZT),
        );
    }

    public function testUmlauteBleibenErhalten(): void
    {
        $token = Token::create(['k' => 7, 'n' => 'Jürgen'], self::SECRET, 60, self::JETZT)['token'];

        self::assertSame('Jürgen', Token::verify($token, self::SECRET, self::JETZT)['n'] ?? null);
    }

    public function testAbgelaufenerTokenIstUngueltig(): void
    {
        $token = Token::create(['k' => 1], self::SECRET, 60, self::JETZT)['token'];

        self::assertNotNull(Token::verify($token, self::SECRET, self::JETZT + 60));   // genau am Ablauf noch gültig
        self::assertNull(Token::verify($token, self::SECRET, self::JETZT + 61));
    }

    public function testFalschesSecretIstUngueltig(): void
    {
        $token = Token::create(['k' => 1], self::SECRET, 60, self::JETZT)['token'];

        self::assertNull(Token::verify($token, 'ein-anderes-secret-mit-32-zeichen-xxxxx', self::JETZT));
    }

    public function testVeraenderterInhaltIstUngueltig(): void
    {
        $token = Token::create(['k' => 1], self::SECRET, 60, self::JETZT)['token'];
        [, $inhalt, $signatur] = explode('.', $token);

        // Konto-ID 1 → 2 tauschen, Signatur bleibt die alte
        $json      = (string) base64_decode(strtr($inhalt, '-_', '+/'));
        $gefaelscht = rtrim(strtr(base64_encode(str_replace('"k":1', '"k":2', $json)), '+/', '-_'), '=');

        self::assertNull(Token::verify(Token::PRAEFIX . $gefaelscht . '.' . $signatur, self::SECRET, self::JETZT));
    }

    public function testKaputteTokensSindUngueltig(): void
    {
        foreach (['', 'mep1.', 'mep1.abc', 'mep2.abc.def', 'mep1.a.b.c', 'Bearer mep1.a.b'] as $kaputt) {
            self::assertNull(Token::verify($kaputt, self::SECRET, self::JETZT), "\"$kaputt\" sollte ungültig sein");
        }
    }
}

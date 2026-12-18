<?php
declare(strict_types=1);

namespace Gateway\Security;

use Gateway\Connection\ConnectionManager;
use Gateway\Http\Controller\LoginController;
use Gateway\Http\HttpFehler;
use Gateway\Http\Request;
use PDOException;

/**
 * Lässt nur Anfragen mit gültigem Token durch (früher angemeldetesKonto() in api.php).
 *
 *   Authorization: Bearer mep1.eyJrIjoxLC…
 *
 * Schnell: HMAC prüfen und ein SELECT pro Anfrage. Das SELECT prüft, ob es das Konto noch gibt:
 * Ein gelöschtes Konto ist sofort gesperrt, auch wenn sein Token noch gültig wäre.
 *
 * P2 ruft der Kernel ihn direkt auf. Ab S1 ist er ein Baustein (Interface Waechter, typ() = 'token').
 */
final class TokenWaechter
{
    /**
     * @param array<string, mixed> $einstellung der Block sicherheit: header, token, login
     */
    public function __construct(
        private readonly array $einstellung,
        private readonly ConnectionManager $verbindungen,
    ) {
    }

    /**
     * Bestanden = keine Ausnahme. Trägt das Konto in den Kontext ein.
     *
     * @throws HttpFehler 401 ohne gültigen Token, 500 wenn die Login-Tabelle nicht zur Config passt
     */
    public function pruefen(Request $request, Kontext $kontext): void
    {
        $headerName = (string) $this->einstellung['header']['name'];
        $praefix    = (string) ($this->einstellung['header']['praefix'] ?? '');

        // "Bearer " abschneiden, Groß-/Kleinschreibung egal ("bearer " geht auch)
        $kopf  = trim($request->header($headerName));
        $token = $praefix !== '' && stripos($kopf, $praefix) === 0 ? substr($kopf, strlen($praefix)) : $kopf;
        $inhalt = $token !== '' ? Token::verify(trim($token), (string) $this->einstellung['token']['secret']) : null;

        $konto = null;
        if ($inhalt !== null && isset($inhalt['k'])) {
            try {
                $konto = Login::find($this->verbindungen->get($this->einstellung['login']['verbindung']),
                                     $this->einstellung['login'], $inhalt['k']);
            } catch (PDOException $e) {
                throw LoginController::loginFehler($e);
            }
        }

        if ($konto === null) {
            throw new HttpFehler(401, 'Nicht angemeldet oder Anmeldung abgelaufen. Zuerst POST api.php/_login mit '
                . 'login und passwort, dann den Token mitschicken: ' . $headerName . ': ' . $praefix . '<token>');
        }
        $kontext->anmelden(Principal::ausKonto($konto));
    }
}

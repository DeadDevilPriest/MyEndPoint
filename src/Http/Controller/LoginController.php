<?php
declare(strict_types=1);

namespace Gateway\Http\Controller;

use Gateway\Connection\ConnectionManager;
use Gateway\Http\HttpFehler;
use Gateway\Http\Request;
use Gateway\Http\Response;
use Gateway\Http\Route;
use Gateway\Mapping\FieldMapper;
use Gateway\Security\KlartextPasswort;
use Gateway\Security\Kontext;
use Gateway\Security\Login;
use Gateway\Security\Token;
use PDOException;

/**
 * POST api.php/_login mit login (Benutzername oder E-Mail) und passwort → Token.
 * Früher anmelden() und loginFehler() in api.php.
 *
 * Das Passwort wird nur hier geprüft (password_verify ist absichtlich langsam).
 * Danach weist der Token aus, den prüft der TokenWaechter.
 */
final class LoginController implements Controller
{
    /**
     * @param array<string, mixed> $sicherheit der Block sicherheit aus der Config
     * @param bool                 $debug      true = Hinweis bei Klartext-Passwort in der Antwort
     */
    public function __construct(
        private readonly array $sicherheit,
        private readonly ConnectionManager $verbindungen,
        private readonly bool $debug,
    ) {
    }

    public function handle(Request $request, Route $route, Kontext $kontext): Response
    {
        if (($this->sicherheit['aktiv'] ?? false) !== true) {
            throw new HttpFehler(404, 'Die Anmeldung ist nicht eingeschaltet (sicherheit.aktiv in config/gateway.php).');
        }
        if ($request->methode !== 'POST' || $route->mitId()) {
            throw new HttpFehler(405, 'Anmelden: POST api.php/_login mit login (Benutzername oder E-Mail) und passwort.',
                                 [], ['Allow' => 'POST']);
        }

        $daten    = FieldMapper::ohneSteuerfelder($request->zeilen[0] ?? []);
        $login    = is_string($daten['login'] ?? null) ? trim($daten['login']) : '';
        $passwort = is_string($daten['passwort'] ?? null) ? $daten['passwort'] : '';
        if ($login === '' || $passwort === '') {
            throw new HttpFehler(400, 'Zum Anmelden login (Benutzername oder E-Mail) und passwort mitschicken.');
        }

        $einstellung = $this->sicherheit['login'];
        $hinweis     = [];
        try {
            $konto = Login::check($this->verbindungen->get($einstellung['verbindung']), $einstellung, $login, $passwort);
        } catch (KlartextPasswort $e) {
            // Hilfe beim Einrichten, nur mit debug: In der Tabelle steht das Passwort im Klartext
            $konto   = null;
            $hinweis = $this->debug ? [$e->getMessage() . ' Hash erzeugen: php bin/passwort-hash.php'] : [];
        } catch (PDOException $e) {
            throw self::loginFehler($e);
        }
        if ($konto === null) {
            throw new HttpFehler(401, 'Anmeldung fehlgeschlagen: Benutzername/E-Mail oder Passwort falsch.', $hinweis);
        }

        $token = Token::create(['k' => $konto['id'], 'n' => $konto['name']],
                               (string) $this->sicherheit['token']['secret'], (int) $this->sicherheit['token']['gueltigkeit']);

        return Response::json(200, [
            'token'      => $token['token'],
            'gueltigBis' => date(DATE_ATOM, $token['gueltigBis']),
            'benutzer'   => ['name' => $konto['name'], 'email' => $konto['email']],
        ])->mitHeader('Cache-Control', 'no-store');   // Token nie zwischenspeichern
    }

    /**
     * Login-Datenbank, -Tabelle oder -Spalte fehlt (MySQL 1049, 1146, 1054)? Dann eine verständliche
     * Meldung statt nur "Serverfehler". Alle anderen Fehler wirft er unverändert weiter.
     * Public, weil der TokenWaechter dieselbe Übersetzung braucht.
     */
    public static function loginFehler(PDOException $e): HttpFehler
    {
        $nummer = (int) ($e->errorInfo[1] ?? $e->getCode());
        if (!in_array($nummer, [1049, 1054, 1146], true)) {
            throw $e;
        }
        error_log('Login: ' . $e->getMessage());

        // 500 mit der PDOException als Ursache: Deren Meldung zeigt der ErrorHandler nur bei debug
        return new HttpFehler(500, 'Die Login-Datenbank passt nicht zur Konfiguration: sicherheit.login in '
                                 . 'config/gateway.php und LOGIN_DB_* in config/.env prüfen.', [], [], $e);
    }
}

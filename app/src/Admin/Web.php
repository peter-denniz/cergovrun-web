<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Db;
use Cergovrun\Konfig;
use Cergovrun\Obsah\Novinky;
use Cergovrun\Obsah\Zverejnenie;
use Cergovrun\Prostredie;
use RuntimeException;
use Throwable;

/**
 * Webový vstup administrácie (volá ho admin/index.php): konfigurácia, PHP relácia, odpoveď.
 * Cookie relácie: HttpOnly, SameSite=Lax, Secure pri https (admin_url mimo localhostu musí byť https),
 * cesta podľa admin_url. ID relácie sa mení po prihlásení aj odhlásení.
 */
final class Web
{
    public static function spusti(): void
    {
        try {
            Prostredie::over(Prostredie::ADMIN);
            $konfig = Konfig::nacitaj();
            $adminUrl = self::adminUrl($konfig);
            $kluc = (string) ($konfig['admin_hmac_kluc'] ?? '');
            if (!preg_match('/^[0-9a-f]{64}$/D', $kluc)) {
                throw new RuntimeException('V konfigurácii chýba admin_hmac_kluc (64 hex znakov), pozri config.example.php');
            }
            $db = Db::pripoj($konfig['db']);
            $teraz = Cas::systemove();

            self::zacniRelaciu(Aplikacia::cestaZUrl($adminUrl), parse_url($adminUrl, PHP_URL_SCHEME) === 'https');
            $relacia = new Relacia($_SESSION, static function (): void {
                session_regenerate_id(true);
            }, $teraz);
            $pouzivatelia = new Pouzivatelia($db);
            $cesta = Aplikacia::cestaZUrl($adminUrl);
            $zdroj = (string) ($konfig['web_zdroj'] ?? dirname(__DIR__, 3));
            $novinky = new NovinkyAkcie(
                new Novinky($db, $teraz),
                new Zverejnenie(
                    $db,
                    $zdroj,
                    (string) ($konfig['zverejnenie_ciel'] ?? ''),
                    (string) ($konfig['nahlad_ciel'] ?? sys_get_temp_dir() . '/cergovrun-nahlad'),
                    is_array($konfig['zverejnenie_adresy'] ?? null) ? $konfig['zverejnenie_adresy'] : [],
                ),
                $zdroj,
                $relacia,
                $cesta,
                $adminUrl,
            );
            $app = new Aplikacia(
                $pouzivatelia,
                new Prihlasenie($pouzivatelia, new Blokovanie($db, $teraz), $kluc, $teraz),
                new Tokeny($db, $teraz),
                $relacia,
                new SuborovaPosta((string) ($konfig['posta_subor'] ?? SuborovaPosta::predvolenySubor())),
                $adminUrl,
                $teraz,
                $novinky,
            );
            $get = $_GET;
            // Náhľad: <cesta>index.php/nahlad/<id>/<súbor> (relatívne odkazy webu potrebujú skutočnú cestu, nie ?a=)
            $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
            $predpona = $cesta . 'index.php/nahlad/';
            if (str_starts_with($uri, $predpona)) {
                $get = ['a' => 'nahlad_subor', 'p' => rawurldecode(substr($uri, strlen($predpona)))];
            }
            $odpoved = $app->spracuj(new Poziadavka(
                (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
                $get,
                $_POST,
                (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            ));
        } catch (Throwable $e) {
            error_log('Administrácia Čergovrun: ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
            $odpoved = new Odpoved(500, '<!doctype html><meta charset="utf-8"><title>Chyba</title>'
                . '<p>Administrácia má chybu. Skúste to neskôr alebo kontaktujte správcu.</p>', ['Content-Type' => 'text/html; charset=utf-8']);
        }
        http_response_code($odpoved->status);
        foreach ($odpoved->hlavicky as $meno => $hodnota) {
            header($meno . ': ' . $hodnota);
        }
        echo $odpoved->telo;
    }

    /** @param array<string, mixed> $konfig */
    public static function adminUrl(array $konfig): string
    {
        $url = (string) ($konfig['admin_url'] ?? '');
        $schema = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        if (!in_array($schema, ['http', 'https'], true) || !is_string($host)) {
            throw new RuntimeException('V konfigurácii chýba admin_url (napr. https://cergovrun.sk/admin/)');
        }
        if ($schema !== 'https' && !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw new RuntimeException('admin_url mimo localhostu musí byť https (cookie relácie je Secure)');
        }
        return $url;
    }

    private static function zacniRelaciu(string $cesta, bool $secure): void
    {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.gc_maxlifetime', (string) (Relacia::NECINNOST_S * 2));
        session_name($secure ? '__Host-cergovrun_admin' : 'cergovrun_admin');
        session_set_cookie_params([
            'lifetime' => 0,
            // __Host- vyžaduje cestu /; bez https cestu obmedzíme na administráciu.
            'path' => $secure ? '/' : $cesta,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if (!session_start()) {
            throw new RuntimeException('Nedá sa spustiť relácia PHP');
        }
    }
}

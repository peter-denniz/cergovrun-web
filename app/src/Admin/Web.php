<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Db;
use Cergovrun\Konfig;
use Cergovrun\Media\Kniznica;
use Cergovrun\Migracie;
use Cergovrun\Media\Spracovanie;
use Cergovrun\Obsah\Galeria;
use Cergovrun\Obsah\Historia;
use Cergovrun\Obsah\Nastavenia;
use Cergovrun\Obsah\Novinky;
use Cergovrun\Obsah\Preteky;
use Cergovrun\Obsah\Stranky;
use Cergovrun\Obsah\VlastneStranky;
use Cergovrun\Obsah\VyzvaSprava;
use Cergovrun\Obsah\Zverejnenie;
use Cergovrun\Prostredie;
use Cergovrun\Zalohy\Zalohy;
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
            $kniznica = new Kniznica($db, (string) ($konfig['media_ulozisko'] ?? ''), new Spracovanie(), $teraz);
            $zverejnenie = new Zverejnenie(
                $db,
                $zdroj,
                (string) ($konfig['zverejnenie_ciel'] ?? ''),
                (string) ($konfig['nahlad_ciel'] ?? sys_get_temp_dir() . '/cergovrun-nahlad'),
                is_array($konfig['zverejnenie_adresy'] ?? null) ? $konfig['zverejnenie_adresy'] : [],
                $kniznica,
            );
            $adresaNahladu = rtrim($adminUrl, '/') . '/index.php/nahlad/';
            $media = new MediaAkcie($kniznica, new Galeria($db, $teraz), $zverejnenie, $zdroj, $relacia, $cesta, $adresaNahladu);
            $novinky = new NovinkyAkcie(
                new Novinky($db, $teraz),
                $zverejnenie,
                $zdroj,
                $relacia,
                $cesta,
                $adminUrl,
                $media,
            );
            $pretekyDb = new Preteky($db, $teraz);
            $preteky = new PretekyAkcie($pretekyDb, $zverejnenie, $zdroj, $relacia, $cesta, $adresaNahladu, $media);
            $historia = new HistoriaAkcie(new Historia($db, $teraz), $zverejnenie, $relacia, $cesta, self::zalohy($konfig, $db, $zdroj, $teraz),
                (int) ($konfig['zaloha_dni'] ?? 30));
            $vlastneDb = new VlastneStranky($db, $teraz);
            $vzhlad = new VzhladAkcie(new Nastavenia($db, $teraz), $zverejnenie, $zdroj, $relacia, $cesta, $pretekyDb, $vlastneDb);
            $vyzvy = new VyzvyAkcie(new VyzvaSprava($db, $teraz), $zverejnenie, $relacia, $cesta, $teraz);
            $stranky = new StrankyAkcie(new Stranky($db, $teraz), $zverejnenie, $zdroj, $relacia, $cesta, $adresaNahladu, $novinky,
                new VlastneAkcie($vlastneDb, $zverejnenie, $zdroj, $relacia, $cesta, $adresaNahladu, $novinky, $media, $pretekyDb));
            $app = new Aplikacia(
                $pouzivatelia,
                new Prihlasenie($pouzivatelia, new Blokovanie($db, $teraz), $kluc, $teraz),
                new Tokeny($db, $teraz),
                $relacia,
                new SuborovaPosta((string) ($konfig['posta_subor'] ?? SuborovaPosta::predvolenySubor())),
                $adminUrl,
                $teraz,
                $novinky,
                $media,
                $preteky,
                $historia,
                $vzhlad,
                $vyzvy,
                $stranky,
                new Migracie($db, Migracie::predvolenyPriecinok()),
            );
            $metoda = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
            if (self::prekrocilLimit($metoda, $_POST, $_FILES, (int) ($_SERVER['CONTENT_LENGTH'] ?? 0))) {
                // nad post_max_size PHP zahodí celé telo (aj CSRF) – jasná správa namiesto „Formulár vypršal“
                $odpoved = new Odpoved(413, Sablony::stranka('Príliš veľké nahratie', Sablony::sprava(\Cergovrun\Media\Limity::spravaPrekrocenia((int) $_SERVER['CONTENT_LENGTH']), true)
                    . '<p><a href="' . Sablony::e($cesta) . '?a=fotky">Späť</a></p>', $cesta, $relacia->csrfToken()));
                self::posli($odpoved);
                return;
            }
            $get = $_GET;
            // Náhľad: <cesta>index.php/nahlad/<id>/<súbor> (relatívne odkazy webu potrebujú skutočnú cestu, nie ?a=)
            $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
            $predpona = $cesta . 'index.php/nahlad/';
            if (str_starts_with($uri, $predpona)) {
                $get = ['a' => 'nahlad_subor', 'p' => rawurldecode(substr($uri, strlen($predpona)))];
            }
            $odpoved = $app->spracuj(new Poziadavka(
                $metoda,
                $get,
                $_POST,
                (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
                self::nahrateSubory($_FILES),
            ));
        } catch (Throwable $e) {
            error_log('Administrácia Čergovrun: ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
            $odpoved = new Odpoved(500, '<!doctype html><meta charset="utf-8"><title>Chyba</title>'
                . '<p>' . self::textChyby(isset($db) ? $db : null) . '</p>', ['Content-Type' => 'text/html; charset=utf-8']);
        }
        self::posli($odpoved);
    }

    /**
     * Text chybovej stránky. Ak chyba vznikla pri nespustených migráciách (napr. sa nedá ani prihlásiť), povie to jasne.
     */
    public static function textChyby(?\PDO $db, ?string $priecinok = null): string
    {
        if ($db !== null) {
            try {
                $stav = (new Migracie($db, $priecinok ?? Migracie::predvolenyPriecinok()))->stav();
                if ($stav['chybajuce'] !== []) {
                    return Sablony::e('Databáza potrebuje aktualizáciu (chýba: ' . implode(', ', $stav['chybajuce'])
                        . '). Správca ju aktualizuje príkazom php app/migruj.php alebo tlačidlom Aktualizovať databázu po prihlásení ako hlavný admin.');
                }
            } catch (Throwable) {
                // pôvodná chyba je v logu, tu stačí všeobecný text
            }
        }
        return 'Administrácia má chybu. Skúste to neskôr alebo kontaktujte správcu.';
    }

    /**
     * POST s telom, ale prázdnym $_POST aj $_FILES = PHP zahodilo telo, lebo presiahlo post_max_size
     * (zahodí sa aj CSRF, takže bez tejto kontroly by používateľ videl len „Formulár vypršal“).
     * @param array<mixed> $post
     * @param array<mixed> $files
     */
    public static function prekrocilLimit(string $metoda, array $post, array $files, int $contentLength): bool
    {
        return $metoda === 'POST' && $post === [] && $files === [] && $contentLength > 0;
    }

    private static function posli(Odpoved $odpoved): void
    {
        http_response_code($odpoved->status);
        foreach ($odpoved->hlavicky as $meno => $hodnota) {
            header($meno . ': ' . $hodnota);
        }
        if ($odpoved->subor !== null) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            readfile($odpoved->subor);
            return;
        }
        echo $odpoved->telo;
    }

    /**
     * $_FILES → [pole => list {meno, cesta, chyba}] (aj pri name="fotky[]"). Súbor, ktorý PHP nenahralo cez HTTP
     * (is_uploaded_file), dostane chybu UPLOAD_ERR_NO_FILE a prázdnu cestu, takže sa nikdy nečíta cudzia cesta.
     * @param array<string, mixed> $files
     * @return array<string, list<array{meno:string, cesta:string, chyba:int}>>
     */
    public static function nahrateSubory(array $files): array
    {
        $von = [];
        foreach ($files as $pole => $f) {
            if (!is_array($f) || !isset($f['name'], $f['tmp_name'], $f['error'])) {
                continue;
            }
            $mena = is_array($f['name']) ? $f['name'] : [$f['name']];
            $cesty = is_array($f['tmp_name']) ? $f['tmp_name'] : [$f['tmp_name']];
            $chyby = is_array($f['error']) ? $f['error'] : [$f['error']];
            foreach ($mena as $i => $meno) {
                $cesta = $cesty[$i] ?? '';
                $chyba = (int) ($chyby[$i] ?? UPLOAD_ERR_NO_FILE);
                if (!is_string($meno) || !is_string($cesta)) {
                    continue; // hlbšie vnorené polia formulára nepoužívame
                }
                if ($chyba === UPLOAD_ERR_OK && !is_uploaded_file($cesta)) {
                    [$cesta, $chyba] = ['', UPLOAD_ERR_NO_FILE];
                }
                $von[(string) $pole][] = ['meno' => $meno, 'cesta' => $chyba === UPLOAD_ERR_OK ? $cesta : '', 'chyba' => $chyba];
            }
        }
        return $von;
    }

    /**
     * Zálohy z configu (zaloha_priecinok); bez neho null (obrazovka Zálohy to oznámi).
     * @param array<string, mixed> $konfig
     */
    public static function zalohy(array $konfig, \PDO $db, string $zdroj, \Closure $teraz): ?Zalohy
    {
        $priecinok = (string) ($konfig['zaloha_priecinok'] ?? '');
        if ($priecinok === '') {
            return null;
        }
        Zalohy::overPriecinok($zdroj, $priecinok, [(string) ($konfig['zverejnenie_ciel'] ?? ''), (string) ($konfig['nahlad_ciel'] ?? ''),
            (string) ($konfig['media_ulozisko'] ?? '')]);
        $media = (string) ($konfig['media_ulozisko'] ?? '');
        return new Zalohy($db, $priecinok, $media === '' ? null : $media, $teraz, (int) ($konfig['zaloha_dni'] ?? 30));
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

<?php
declare(strict_types=1);

namespace Cergovrun\Zalohy;

use Cergovrun\Generator\Subory;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use PDO;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Vlastné zálohy (krok 9): DB + médiá do jedného súboru `zaloha-RRRRMMDD-HHMMSS.tar` v priečinku z configu
 * (`zaloha_priecinok`, mimo webrootu, mimo repa alebo v dist/). V archíve: `databaza.sql.gz` (Vypis), `media/…`
 * (kópia úložiska médií) a `info.json` (čas, počty riadkov, SHA-256 výpisu).
 * Rotácia: zmažú sa zálohy staršie ako `zaloha_dni` (30), najnovšia ostane vždy. Maže len súbory s vlastným vzorom mena.
 * obnov() nahrá zálohu do DB – v kroku 9 len do DB, ktorej meno končí `_test` (ostrá obnova je ručná, README).
 */
final class Zalohy
{
    public const VZOR = '/^zaloha-(\d{8})-(\d{6})\.tar$/D';
    private const SQL = 'databaza.sql.gz';

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(
        private readonly PDO $db,
        private readonly string $priecinok,
        private readonly ?string $media,
        private readonly Closure $teraz,
        private readonly int $dni = 30,
    ) {
        if (trim($priecinok) === '') {
            throw new RuntimeException('Priečinok záloh nie je nastavený (config: zaloha_priecinok)');
        }
    }

    public function priecinok(): string
    {
        return rtrim(str_replace('\\', '/', $this->priecinok), '/');
    }

    /**
     * Vytvorí zálohu a urobí rotáciu.
     * @return array{meno:string, velkost:int, tabulky:array<string, int>, media:int, zmazane:list<string>}
     */
    public function vytvor(): array
    {
        $teraz = ($this->teraz)()->setTimezone(new DateTimeZone('UTC'));
        $meno = 'zaloha-' . $teraz->format('Ymd-His') . '.tar';
        $ciel = $this->priecinok() . '/' . $meno;
        if (file_exists($ciel)) {
            throw new RuntimeException('Záloha s týmto časom už existuje, skúste to o sekundu.');
        }
        Subory::priecinok($this->priecinok());
        $docasny = $this->priecinok() . '/.tvori-' . bin2hex(random_bytes(6));
        $tar = $docasny . '.tar';
        try {
            Subory::priecinok($docasny);
            $gz = gzopen($docasny . '/' . self::SQL, 'wb6');
            if ($gz === false) {
                throw new RuntimeException('Nedá sa zapísať výpis DB');
            }
            $hash = hash_init('sha256');
            try {
                $tabulky = Vypis::zapis($this->db, static function (string $s) use ($gz, $hash): void {
                    hash_update($hash, $s);
                    if (gzwrite($gz, $s) !== strlen($s)) {
                        throw new RuntimeException('Zápis výpisu DB zlyhal (miesto na disku?)');
                    }
                }, $teraz->format('Y-m-d H:i:s'));
            } finally {
                gzclose($gz);
            }
            $media = 0;
            if ($this->media !== null && is_dir($this->media)) {
                $media = self::kopiruj($this->media, $docasny . '/media');
            }
            file_put_contents($docasny . '/info.json', json_encode([
                'vytvorene' => $teraz->format('Y-m-d H:i:s'), 'tabulky' => $tabulky, 'media_suborov' => $media,
                'sha256_sql' => hash_final($hash),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $archiv = new PharData($tar);
            $archiv->buildFromDirectory($docasny);
            unset($archiv);
            if (!rename($tar, $ciel)) {
                throw new RuntimeException('Zálohu sa nepodarilo uložiť');
            }
        } catch (Throwable $e) {
            @unlink($tar);
            throw $e;
        } finally {
            Subory::zmaz($docasny);
        }
        return ['meno' => $meno, 'velkost' => (int) filesize($ciel), 'tabulky' => $tabulky, 'media' => $media, 'zmazane' => $this->rotuj()];
    }

    /** @return list<array{meno:string, kedy:string, velkost:int}> najnovšie prvé */
    public function zoznam(): array
    {
        $von = [];
        foreach (is_dir($this->priecinok()) ? (scandir($this->priecinok()) ?: []) : [] as $meno) {
            if (preg_match(self::VZOR, $meno, $m) && is_file($this->priecinok() . '/' . $meno)) {
                $kedy = DateTimeImmutable::createFromFormat('YmdHis', $m[1] . $m[2], new DateTimeZone('UTC'));
                $von[] = ['meno' => $meno, 'kedy' => $kedy === false ? '' : $kedy->format('Y-m-d H:i:s'),
                    'velkost' => (int) filesize($this->priecinok() . '/' . $meno)];
            }
        }
        usort($von, static fn (array $a, array $b): int => strcmp($b['meno'], $a['meno']));
        return $von;
    }

    /** Cesta zálohy podľa mena (len vlastný vzor mena, žiadna iná cesta). */
    public function cesta(string $meno): ?string
    {
        if (!preg_match(self::VZOR, $meno)) {
            return null;
        }
        $koren = realpath($this->priecinok());
        $subor = $koren === false ? false : realpath($koren . DIRECTORY_SEPARATOR . $meno);
        return $subor !== false && is_file($subor) && dirname($subor) === $koren ? $subor : null;
    }

    /** Zmaže zálohy staršie ako $dni dní; najnovšia ostane vždy. @return list<string> zmazané mená */
    public function rotuj(): array
    {
        $hranica = ($this->teraz)()->setTimezone(new DateTimeZone('UTC'))->modify('-' . max(1, $this->dni) . ' days')->format('Y-m-d H:i:s');
        $zmazane = [];
        foreach (array_slice($this->zoznam(), 1) as $z) {
            if ($z['kedy'] !== '' && $z['kedy'] < $hranica && @unlink($this->priecinok() . '/' . $z['meno'])) {
                $zmazane[] = $z['meno'];
            }
        }
        return $zmazane;
    }

    /**
     * Nahrá zálohu do DB $ciel (meno musí končiť _test) a médiá do $mediaCiel (nesmie existovať alebo musí byť prázdny).
     * @return array{prikazov:int, media:int, info:array<string, mixed>}
     */
    public static function obnov(string $archiv, PDO $ciel, ?string $mediaCiel = null): array
    {
        $nazov = (string) $ciel->query('SELECT DATABASE()')->fetchColumn();
        if (!preg_match('/^[a-z0-9_]+_test$/D', $nazov)) {
            throw new RuntimeException("Obnova je dovolená len do DB, ktorej meno končí _test (je '{$nazov}')");
        }
        if ($mediaCiel !== null && is_dir($mediaCiel) && (scandir($mediaCiel) ?: []) !== ['.', '..']) {
            throw new RuntimeException('Cieľ médií nie je prázdny: ' . $mediaCiel);
        }
        $docasny = sys_get_temp_dir() . '/cergovrun-obnova-' . bin2hex(random_bytes(6));
        try {
            self::rozbal($archiv, $docasny);
            $info = json_decode((string) @file_get_contents($docasny . '/info.json'), true);
            $sql = @gzdecode((string) @file_get_contents($docasny . '/' . self::SQL));
            if ($sql === false || !is_array($info)) {
                throw new RuntimeException('Záloha je poškodená (chýba výpis DB alebo info.json)');
            }
            if (isset($info['sha256_sql']) && !hash_equals((string) $info['sha256_sql'], hash('sha256', $sql))) {
                throw new RuntimeException('Záloha je poškodená (kontrolný súčet výpisu nesedí)');
            }
            $prikazov = Vypis::nahraj($ciel, $sql);
            $media = 0;
            if ($mediaCiel !== null && is_dir($docasny . '/media')) {
                $media = self::kopiruj($docasny . '/media', $mediaCiel);
            }
            return ['prikazov' => $prikazov, 'media' => $media, 'info' => $info];
        } finally {
            Subory::zmaz($docasny);
        }
    }

    /** Rozbalí archív zálohy; povolené sú len očakávané mená (žiadne .., absolútne cesty ani iné súbory). */
    public static function rozbal(string $archiv, string $ciel): void
    {
        if (!is_file($archiv)) {
            throw new RuntimeException('Záloha neexistuje: ' . $archiv);
        }
        $tar = new PharData($archiv);
        $predpona = 'phar://' . str_replace('\\', '/', (string) realpath($archiv)) . '/';
        foreach (new RecursiveIteratorIterator($tar) as $subor) {
            $vnutri = substr(str_replace('\\', '/', (string) $subor->getPathname()), strlen($predpona));
            if (!preg_match('~^(databaza\.sql\.gz|info\.json|media/(fotky|subory)/[A-Za-z0-9._-]{1,120})$~D', $vnutri) || str_contains($vnutri, '..')) {
                throw new RuntimeException('Záloha obsahuje nečakaný súbor: ' . $vnutri);
            }
        }
        Subory::priecinok($ciel);
        $tar->extractTo($ciel, null, true);
        unset($tar);
    }

    /**
     * Priečinok záloh: mimo repa alebo v dist/ (v .gitignore), mimo priečinkov webov, náhľadov a médií.
     * @param list<string> $zakazane
     */
    public static function overPriecinok(string $repo, string $priecinok, array $zakazane): void
    {
        if (trim($priecinok) === '') {
            throw new RuntimeException('Priečinok záloh nie je nastavený (config: zaloha_priecinok)');
        }
        $p = self::kanonicka($priecinok);
        $r = self::kanonicka($repo);
        if (($p === $r || str_starts_with($p, $r . '/')) && !str_starts_with($p, $r . '/dist/')) {
            throw new RuntimeException('Priečinok záloh musí byť mimo repa alebo v dist/<priečinok> (zálohy nesmú do gitu)');
        }
        foreach ($zakazane as $z) {
            if (trim($z) === '') {
                continue;
            }
            $z = self::kanonicka($z);
            if ($p === $z || str_starts_with($p, $z . '/') || str_starts_with($z, $p . '/')) {
                throw new RuntimeException('Priečinok záloh musí byť mimo cieľa zverejnenia, náhľadov a úložiska médií');
            }
        }
    }

    /** Skopíruje strom súborov (bez skrytých). Vráti počet súborov. */
    private static function kopiruj(string $z, string $do): int
    {
        Subory::priecinok($do);
        $n = 0;
        $zaklad = strlen(rtrim(str_replace('\\', '/', (string) realpath($z)), '/')) + 1;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($z, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $cesta = str_replace('\\', '/', (string) $f->getRealPath());
            $rel = substr($cesta, $zaklad);
            if ($rel === '' || preg_match('~(^|/)\.~', $rel)) {
                continue;
            }
            if ($f->isDir()) {
                Subory::priecinok($do . '/' . $rel);
            } elseif (copy($cesta, $do . '/' . $rel)) {
                $n++;
            } else {
                throw new RuntimeException('Kopírovanie zlyhalo: ' . $rel);
            }
        }
        return $n;
    }

    private static function kanonicka(string $p): string
    {
        $p = rtrim(str_replace('\\', '/', $p), '/');
        $existujuci = $p;
        $zvysok = '';
        while (!file_exists($existujuci) && dirname($existujuci) !== $existujuci) {
            $zvysok = '/' . basename($existujuci) . $zvysok;
            $existujuci = dirname($existujuci);
        }
        return strtolower(rtrim(str_replace('\\', '/', (string) (realpath($existujuci) ?: $existujuci)), '/') . $zvysok);
    }
}

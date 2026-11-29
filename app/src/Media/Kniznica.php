<?php
declare(strict_types=1);

namespace Cergovrun\Media;

use Cergovrun\Generator\Subory;
use Cergovrun\Obsah\Clanok;
use Cergovrun\Obsah\GaleriaDatum;
use Closure;
use DateTimeImmutable;
use DomainException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Knižnica médií (adm_media + úložisko na disku, krok 6).
 *
 * Úložisko (config media_ulozisko) je mimo webrootu: fotky/<nazov>-<šírka>.<prípona>, subory/<nazov>.<pdf|gpx>.
 * Mená vytvára server (náhodné hex, pri súbore ASCII z názvu + náhodná prípona), cesta od používateľa sa nikde
 * nepoužije. Na web sa dostanú pri zverejnení: suboryNaWeb() → web klubu media/… a media/subory/….
 * V obsahu (novinky.json, galeria.json) sa ukladá relatívna cesta od koreňa webu klubu (ako galeria/…).
 */
final class Kniznica
{
    public const WEB_FOTKY = 'media/';
    public const WEB_SUBORY = 'media/subory/';
    /** Šírka variantu, ktorý ide do článku; galéria berie najväčší (zväčšenie po kliknutí). */
    public const SIRKA_CLANKU = 960;

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(
        private readonly PDO $db,
        private readonly string $ulozisko,
        private readonly Spracovanie $spracovanie,
        private readonly Closure $teraz,
    ) {
        if (trim($ulozisko) === '') {
            throw new RuntimeException('Úložisko médií nie je nastavené (config: media_ulozisko)');
        }
    }

    public function ulozisko(): string
    {
        return rtrim($this->ulozisko, '\\/');
    }

    /** Nahratie fotky: overenie, varianty bez EXIF, záznam v DB. Vráti id. */
    public function pridajFotku(string $docasny, string $povodneMeno, string $popis, int $kto, string $datumFotenia = ''): int
    {
        $popis = self::overPopis($popis, 200);
        $priecinok = $this->ulozisko() . '/fotky';
        Subory::priecinok($priecinok);
        $nazov = bin2hex(random_bytes(8));
        // dátum od prehliadača (ten fotku zmenšil, čím EXIF zanikol); ak chýba alebo je zlý, skúsi sa EXIF pôvodného súboru
        $teraz = ($this->teraz)();
        $datum = Limity::overDatum($datumFotenia, $teraz) ?? Limity::overDatum(Spracovanie::datumZExif($docasny), $teraz);
        $v = $this->spracovanie->fotka($docasny, $priecinok, $nazov);
        try {
            $this->vloz('fotka', $nazov, $v['typ'], $v['sirka'], $v['vyska'], $v['varianty'], $v['velkost'], $povodneMeno, $popis, $kto, $datum);
        } catch (Throwable $e) {
            foreach ($v['varianty'] as [, , $subor]) {
                @unlink($priecinok . '/' . $subor);
            }
            throw $e;
        }
        return (int) $this->db->lastInsertId();
    }

    /** Nahratie súboru na stiahnutie (PDF/GPX bez úprav). $nazov = názov pre návštevníkov. Vráti id. */
    public function pridajSubor(string $docasny, string $povodneMeno, string $nazov, int $kto): int
    {
        $nazov = self::overPopis($nazov, 120);
        if ($nazov === '') {
            throw new DomainException('Zadajte názov súboru (napr. Propozície 2026).');
        }
        $priecinok = $this->ulozisko() . '/subory';
        Subory::priecinok($priecinok);
        $zaklad = substr(Clanok::slug($nazov), 0, 40);
        $meno = rtrim($zaklad === '' ? 'subor' : $zaklad, '-') . '-' . bin2hex(random_bytes(4));
        $v = $this->spracovanie->subor($docasny, $priecinok, $meno);
        try {
            $this->vloz('subor', $meno, $v['typ'], 0, 0, [[0, 0, $v['subor']]], $v['velkost'], $povodneMeno, $nazov, $kto);
        } catch (Throwable $e) {
            @unlink($priecinok . '/' . $v['subor']);
            throw $e;
        }
        return (int) $this->db->lastInsertId();
    }

    /**
     * @return list<array{id:int, druh:string, nazov:string, typ:string, sirka:int, vyska:int, varianty:list<array{0:int,1:int,2:string}>, velkost:int, povodne_meno:string, popis:string, nahrate:string, nahral:string}>
     */
    public function zoznam(string $druh): array
    {
        $q = $this->db->prepare("SELECT m.*, COALESCE(NULLIF(p.meno, ''), p.email, '') AS kto FROM adm_media m
            LEFT JOIN adm_pouzivatelia p ON p.id = m.nahral WHERE m.druh = ? ORDER BY m.nahrate DESC, m.id DESC");
        $q->execute([$druh]);
        return array_map(self::riadok(...), $q->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function najdi(int $id): ?array
    {
        $q = $this->db->prepare("SELECT m.*, '' AS kto FROM adm_media m WHERE m.id = ?");
        $q->execute([$id]);
        $r = $q->fetch();
        return $r === false ? null : self::riadok($r);
    }

    public function upravPopis(int $id, string $popis): void
    {
        $m = $this->najdi($id);
        if ($m === null) {
            throw new DomainException('Položka neexistuje.');
        }
        $popis = self::overPopis($popis, $m['druh'] === 'subor' ? 120 : 200);
        if ($m['druh'] === 'subor' && $popis === '') {
            throw new DomainException('Názov súboru je povinný.');
        }
        $this->db->prepare('UPDATE adm_media SET popis = ? WHERE id = ?')->execute([$popis, $id]);
    }

    /**
     * Ručná úprava dňa odfotenia fotky („24. 10. 2026“ alebo „2026-10-24“). Prázdny text dátum zmaže (fotka potom
     * ide podľa dátumu nahratia). Ak je deň rovnaký ako doterajší, nič sa nemení (ostane aj čas z fotoaparátu);
     * nový deň sa uloží s časom 00:00:00. Zlý dátum = DomainException.
     */
    public function upravDatum(int $id, string $text): void
    {
        $m = $this->najdi($id);
        if ($m === null || $m['druh'] !== 'fotka') {
            throw new DomainException('Položka neexistuje.');
        }
        [$den, $chyba] = GaleriaDatum::overDen($text, ($this->teraz)());
        if ($chyba !== null) {
            throw new DomainException($chyba);
        }
        if ($den !== null && $m['datum_fotenia'] !== null && substr($m['datum_fotenia'], 0, 10) === $den) {
            return;
        }
        $this->db->prepare('UPDATE adm_media SET datum_fotenia = ? WHERE id = ?')->execute([$den === null ? null : $den . ' 00:00:00', $id]);
    }

    /** Zmaže položku aj súbory. Použitú v obsahu (aj v koncepte) odmietne. */
    public function zmaz(int $id): void
    {
        $m = $this->najdi($id);
        if ($m === null) {
            throw new DomainException('Položka neexistuje.');
        }
        $kde = $this->pouzitie($m);
        if ($kde !== []) {
            throw new DomainException('Nedá sa zmazať, používa sa v: ' . implode(', ', $kde) . '. Najprv ju tam odoberte.');
        }
        $this->db->prepare('DELETE FROM adm_media WHERE id = ?')->execute([$id]);
        $priecinok = $this->ulozisko() . '/' . ($m['druh'] === 'fotka' ? 'fotky' : 'subory');
        foreach ($m['varianty'] as [, , $subor]) {
            @unlink($priecinok . '/' . $subor);
        }
    }

    /**
     * Kde sa položka používa (názvy obsahu). Meno je náhodné, preto stačí hľadať ho v texte data a koncept.
     * @param array<string, mixed> $m
     * @return list<string>
     */
    public function pouzitie(array $m): array
    {
        $q = $this->db->prepare("SELECT typ, kluc FROM adm_obsah WHERE data LIKE ? OR koncept LIKE ? ORDER BY typ, kluc");
        $vzor = '%' . $m['nazov'] . ($m['druh'] === 'fotka' ? '-' : '.') . '%';
        $q->execute([$vzor, $vzor]);
        return array_map(static fn (array $r): string => ($r['typ'] === 'album' ? 'galéria' : $r['typ']) . ' ' . $r['kluc'], $q->fetchAll());
    }

    /** Cesta variantu na webe klubu (relatívne od koreňa webu). @param array<string, mixed> $m */
    public static function webCesta(array $m, ?int $sirka = null): string
    {
        if ($m['druh'] === 'subor') {
            return self::WEB_SUBORY . $m['varianty'][0][2];
        }
        $varianty = $m['varianty'];
        $v = $sirka === null ? $varianty[count($varianty) - 1] : null;
        if ($v === null) {
            [$w] = Rozmery::hlavny(array_map(static fn (array $x): array => [$x[0], $x[1]], $varianty), $sirka);
            foreach ($varianty as $x) {
                if ($x[0] === $w) {
                    $v = $x;
                }
            }
        }
        return self::WEB_FOTKY . $v[2];
    }

    /** Najmenší variant (náhľad v administrácii). @param array<string, mixed> $m */
    public static function nahladovy(array $m): string
    {
        return (string) $m['varianty'][0][2];
    }

    /**
     * Všetky súbory knižnice pre web klubu: [cesta na webe => súbor v úložisku].
     * @return array<string, string>
     */
    public function suboryNaWeb(): array
    {
        $von = [];
        foreach ($this->db->query('SELECT druh, varianty FROM adm_media ORDER BY id')->fetchAll() as $r) {
            $priecinok = $this->ulozisko() . '/' . ($r['druh'] === 'fotka' ? 'fotky' : 'subory');
            foreach (self::varianty((string) $r['varianty']) as [, , $subor]) {
                $von[($r['druh'] === 'fotka' ? self::WEB_FOTKY : self::WEB_SUBORY) . $subor] = $priecinok . '/' . $subor;
            }
        }
        return $von;
    }

    /** Súbor z úložiska pre administráciu (náhľady fotiek). Len registrované mená, inak null. */
    public function suborPreAdmin(string $meno): ?array
    {
        if (!preg_match('/^([a-z0-9-]{1,100})(-\d{1,5})?\.(jpg|png|webp|pdf|gpx)$/D', $meno)) {
            return null;
        }
        foreach ($this->db->query('SELECT druh, typ, varianty FROM adm_media')->fetchAll() as $r) {
            foreach (self::varianty((string) $r['varianty']) as [, , $subor]) {
                if ($subor === $meno) {
                    $cesta = $this->ulozisko() . '/' . ($r['druh'] === 'fotka' ? 'fotky' : 'subory') . '/' . $subor;
                    return is_file($cesta) ? ['cesta' => $cesta, 'typ' => (string) $r['typ']] : null;
                }
            }
        }
        return null;
    }

    /**
     * Text GPX súboru z knižnice podľa cesty na webe (`media/subory/<meno>.gpx`). Súbor sa nájde len cez záznam v knižnici,
     * cesta od používateľa sa na disk nepoužije. Neznámy, chýbajúci alebo príliš veľký súbor = null.
     */
    public function obsahGpx(string $webCesta): ?string
    {
        if (!str_starts_with($webCesta, self::WEB_SUBORY)) {
            return null;
        }
        $meno = substr($webCesta, strlen(self::WEB_SUBORY));
        $s = str_ends_with($meno, '.gpx') ? $this->suborPreAdmin($meno) : null;
        if ($s === null || (int) filesize($s['cesta']) > 25 * 1024 * 1024) {
            return null;
        }
        $text = file_get_contents($s['cesta']);
        return $text === false ? null : $text;
    }

    /** Text bez riadiacich znakov, bez < > " a HTML entít (môže sa skopírovať do obrazok_popis). */
    public static function overPopis(string $text, int $max): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new DomainException('Text má neplatné kódovanie.');
        }
        $text = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text));
        if (mb_strlen($text) > $max) {
            throw new DomainException('Text je príliš dlhý (najviac ' . $max . ' znakov).');
        }
        if (preg_match('/[<>"]|&(#?[a-z0-9]+);/i', $text)) {
            throw new DomainException('Text nesmie obsahovať znaky < > " ani HTML entity (použite „ “).');
        }
        return $text;
    }

    /** Pôvodné meno len na zobrazenie: bez ciest a riadiacich znakov, najviac 200 znakov. */
    public static function cisteMeno(string $meno): string
    {
        if (!mb_check_encoding($meno, 'UTF-8')) {
            return '';
        }
        $meno = (string) preg_replace('~^.*[\\\\/]~', '', $meno);
        return mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/', '', $meno)), 0, 200);
    }

    /** @param list<array{0:int,1:int,2:string}> $varianty */
    private function vloz(string $druh, string $nazov, string $typ, int $w, int $h, array $varianty, int $velkost,
        string $povodneMeno, string $popis, int $kto, ?string $datumFotenia = null): void
    {
        $this->db->prepare('INSERT INTO adm_media (druh, nazov, typ, sirka, vyska, varianty, velkost, povodne_meno, popis, nahral, nahrate, datum_fotenia)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$druh, $nazov, $typ, $w, $h,
            json_encode($varianty, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $velkost, self::cisteMeno($povodneMeno), $popis,
            $kto, ($this->teraz)()->format('Y-m-d H:i:s'), $datumFotenia]);
    }

    /** @return list<array{0:int,1:int,2:string}> */
    private static function varianty(string $json): array
    {
        $v = json_decode($json, true);
        return is_array($v) ? array_values(array_filter($v, static fn (mixed $x): bool => is_array($x) && count($x) === 3
            && is_int($x[0]) && is_int($x[1]) && is_string($x[2]) && preg_match('/^[a-z0-9-]+\.[a-z]{3,4}$/D', $x[2]) === 1)) : [];
    }

    /** @param array<string, mixed> $r */
    private static function riadok(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'druh' => (string) $r['druh'], 'nazov' => (string) $r['nazov'], 'typ' => (string) $r['typ'],
            'sirka' => (int) $r['sirka'], 'vyska' => (int) $r['vyska'], 'varianty' => self::varianty((string) $r['varianty']),
            'velkost' => (int) $r['velkost'], 'povodne_meno' => (string) $r['povodne_meno'], 'popis' => (string) $r['popis'],
            'nahrate' => (string) $r['nahrate'], 'nahral' => (string) $r['kto'],
            'datum_fotenia' => isset($r['datum_fotenia']) ? (string) $r['datum_fotenia'] : null,
        ];
    }
}

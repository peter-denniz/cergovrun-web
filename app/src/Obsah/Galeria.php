<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Closure;
use DateTimeImmutable;
use DomainException;
use PDO;

/**
 * Album galérie v adm_obsah (typ album, kľúč galeria; dnes jeden, galeria.json). Rovnaké pravidlá ako Novinky:
 * úprava zverejneného albumu ide do `koncept`, na web sa dostane až po Zverejniť; `verzia` chráni pred súbežnou úpravou.
 *
 * Fotka albumu: {subor, popis, titulok, vyrez}. subor = cesta zo zoznamu povolených (galeria/… z repa alebo
 * media/… z knižnice), vyrez = object-position „X% Y%“ alebo prázdny. uvod.js tieto polia escapuje.
 * Voliteľné: datum („RRRR-MM-DD“ alebo s časom) a datum_zdroj (pozri GaleriaDatum), v albume datum = dátum albumu.
 * Pole sa zapíše len keď je dátum známy, takže staré dáta ostávajú bajtovo rovnaké.
 */
final class Galeria
{
    public const KLUC = 'galeria';
    public const MAX = ['popis' => 200, 'titulok' => 120];

    private readonly Historia $historia;

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(private readonly PDO $db, private readonly Closure $teraz)
    {
        $this->historia = new Historia($db, $teraz);
    }

    /** @return array{id:int, stav:string, verzia:int, ma_koncept:bool, data:array<string, mixed>}|null */
    public function najdi(): ?array
    {
        $q = $this->db->prepare("SELECT id, stav, verzia, data, koncept FROM adm_obsah WHERE typ = 'album' AND kluc = ?");
        $q->execute([self::KLUC]);
        $r = $q->fetch();
        if ($r === false) {
            return null;
        }
        $d = json_decode((string) ($r['koncept'] ?? $r['data']), true, 64, JSON_THROW_ON_ERROR);
        return ['id' => (int) $r['id'], 'stav' => (string) $r['stav'], 'verzia' => (int) $r['verzia'],
            'ma_koncept' => $r['koncept'] !== null, 'data' => is_array($d) ? $d : []];
    }

    public function dnes(): DateTimeImmutable
    {
        return ($this->teraz)();
    }

    public function pracovnaVerzia(): ?string
    {
        $q = $this->db->prepare("SELECT COALESCE(koncept, data) FROM adm_obsah WHERE typ = 'album' AND kluc = ?");
        $q->execute([self::KLUC]);
        $v = $q->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /**
     * Overí fotky z formulára. $fotky = list polí {subor, popis, titulok, vyrez, datum_rucne?}.
     * Dátum fotky: ručný (datum_rucne, prázdny = automaticky), inak z knižnice ($media[subor] = {fotenie, nahrate}),
     * inak dátum albumu ($datumAlbumu), inak dátum nahratia (pozri GaleriaDatum). Zapíše sa len keď je známy.
     * @param list<array<string, mixed>> $fotky
     * @param list<string> $povolene
     * @param array<string, array{fotenie: ?string, nahrate: ?string}> $media
     * @return array{0: list<array<string, string>>, 1: array<int, string>}
     */
    public static function overFotky(array $fotky, array $povolene, array $media = [], ?string $datumAlbumu = null,
        ?DateTimeImmutable $teraz = null): array
    {
        $teraz ??= new DateTimeImmutable();
        $von = [];
        $chyby = [];
        foreach (array_values($fotky) as $i => $f) {
            $t = static fn (string $k): string => is_string($f[$k] ?? null) && mb_check_encoding($f[$k], 'UTF-8')
                ? trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $f[$k])) : '';
            $polozka = ['subor' => $t('subor'), 'popis' => $t('popis'), 'titulok' => $t('titulok'), 'vyrez' => $t('vyrez')];
            [$rucne, $chybaDatumu] = GaleriaDatum::overDen($t('datum_rucne'), $teraz);
            $m = $media[$polozka['subor']] ?? ['fotenie' => null, 'nahrate' => null];
            $d = GaleriaDatum::urci($rucne, $m['fotenie'], $datumAlbumu, $m['nahrate']);
            if ($chybaDatumu !== null) {
                $polozka += ['datum' => $t('datum_rucne'), 'datum_zdroj' => 'rucne']; // nech sa v formulári ukáže, čo redaktor napísal
            } elseif ($d['datum'] !== null) {
                $polozka += ['datum' => $d['datum'], 'datum_zdroj' => (string) $d['zdroj']];
            }
            if (!in_array($polozka['subor'], $povolene, true)) {
                $chyby[$i] = 'Fotka nie je v knižnici.';
            } elseif ($polozka['popis'] === '') {
                $chyby[$i] = 'Fotka potrebuje popis (pre nevidiacich).';
            } elseif (mb_strlen($polozka['popis']) > self::MAX['popis'] || mb_strlen($polozka['titulok']) > self::MAX['titulok']) {
                $chyby[$i] = 'Popis alebo titulok je príliš dlhý.';
            } elseif ($polozka['vyrez'] !== '' && !self::jeVyrez($polozka['vyrez'])) {
                $chyby[$i] = 'Výrez musí byť v tvare „50% 35%“ (vodorovne, zvisle; 0–100 %).';
            } elseif ($chybaDatumu !== null) {
                $chyby[$i] = $chybaDatumu;
            }
            $von[] = $polozka;
        }
        return [$von, $chyby];
    }

    public static function jeVyrez(string $v): bool
    {
        return preg_match('/^(\d{1,3})% (\d{1,3})%$/D', $v, $m) === 1 && (int) $m[1] <= 100 && (int) $m[2] <= 100;
    }

    /**
     * Uloží fotky do pracovnej verzie albumu (ostatné kľúče a ich poradie ostanú).
     * $datumAlbumu: null = dátum albumu ostane, '' = zmaže sa, inak „RRRR-MM-DD“ (už overený).
     * @param list<array<string, string>> $fotky
     */
    public function uloz(array $fotky, int $verzia, int $kto, ?string $datumAlbumu = null): int
    {
        $album = $this->najdi();
        if ($album === null) {
            throw new DomainException('Galéria v databáze chýba (najprv treba importovať data/*.json).');
        }
        $data = $album['data'];
        $data['fotky'] = $fotky;
        if ($datumAlbumu === '') {
            unset($data['datum']);
        } elseif ($datumAlbumu !== null) {
            $data['datum'] = $datumAlbumu;
        }
        $text = Formatovac::kompaktne($data);
        $q = $this->db->prepare("UPDATE adm_obsah SET data = IF(stav = 'koncept', ?, data), koncept = IF(stav = 'koncept', NULL, ?),
            verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ? AND verzia = ?");
        $this->historia->zmen($album['id'], 'uprava', $kto, function () use ($q, $text, $kto, $album, $verzia): void {
            $q->execute([$text, $text, $kto, $this->cas(), $album['id'], $verzia]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Galériu medzitým zmenil niekto iný. Otvorte ju znova a zmeny urobte ešte raz.');
            }
        });
        return $album['id'];
    }

    /** Pracovnú verziu dá na web. Volá sa v transakcii zverejnenia. */
    public function oznacZverejnene(int $kto): void
    {
        $this->historia->zmen($this->id(), 'zverejnenie', $kto, function () use ($kto): void {
            $this->db->prepare("UPDATE adm_obsah SET data = COALESCE(koncept, data), koncept = NULL, stav = 'zverejnene',
                zverejnene = ?, verzia = verzia + 1, upravil = ?, upravene = ? WHERE typ = 'album' AND kluc = ?")
                ->execute([$this->cas(), $kto, $this->cas(), self::KLUC]);
        });
    }

    public function zahodZmeny(int $kto): void
    {
        $this->historia->zmen($this->id(), 'zahodenie', $kto, function () use ($kto): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET koncept = NULL, verzia = verzia + 1, upravil = ?, upravene = ?
                WHERE typ = 'album' AND kluc = ? AND koncept IS NOT NULL");
            $q->execute([$kto, $this->cas(), self::KLUC]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Galéria nemá neuverejnené zmeny.');
            }
        });
    }

    private function id(): int
    {
        $q = $this->db->prepare("SELECT id FROM adm_obsah WHERE typ = 'album' AND kluc = ?");
        $q->execute([self::KLUC]);
        $id = $q->fetchColumn();
        if ($id === false) {
            throw new DomainException('Galéria v databáze chýba (najprv treba importovať data/*.json).');
        }
        return (int) $id;
    }

    private function cas(): string
    {
        return ($this->teraz)()->format('Y-m-d H:i:s');
    }
}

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

    public function pracovnaVerzia(): ?string
    {
        $q = $this->db->prepare("SELECT COALESCE(koncept, data) FROM adm_obsah WHERE typ = 'album' AND kluc = ?");
        $q->execute([self::KLUC]);
        $v = $q->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /**
     * Overí fotky z formulára. $fotky = list polí {subor, popis, titulok, vyrez}.
     * @param list<array<string, mixed>> $fotky
     * @param list<string> $povolene
     * @return array{0: list<array{subor:string, popis:string, titulok:string, vyrez:string}>, 1: array<int, string>}
     */
    public static function overFotky(array $fotky, array $povolene): array
    {
        $von = [];
        $chyby = [];
        foreach (array_values($fotky) as $i => $f) {
            $t = static fn (string $k): string => is_string($f[$k] ?? null) && mb_check_encoding($f[$k], 'UTF-8')
                ? trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $f[$k])) : '';
            $polozka = ['subor' => $t('subor'), 'popis' => $t('popis'), 'titulok' => $t('titulok'), 'vyrez' => $t('vyrez')];
            if (!in_array($polozka['subor'], $povolene, true)) {
                $chyby[$i] = 'Fotka nie je v knižnici.';
            } elseif ($polozka['popis'] === '') {
                $chyby[$i] = 'Fotka potrebuje popis (pre nevidiacich).';
            } elseif (mb_strlen($polozka['popis']) > self::MAX['popis'] || mb_strlen($polozka['titulok']) > self::MAX['titulok']) {
                $chyby[$i] = 'Popis alebo titulok je príliš dlhý.';
            } elseif ($polozka['vyrez'] !== '' && !self::jeVyrez($polozka['vyrez'])) {
                $chyby[$i] = 'Výrez musí byť v tvare „50% 35%“ (vodorovne, zvisle; 0–100 %).';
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
     * @param list<array{subor:string, popis:string, titulok:string, vyrez:string}> $fotky
     */
    public function uloz(array $fotky, int $verzia, int $kto): int
    {
        $album = $this->najdi();
        if ($album === null) {
            throw new DomainException('Galéria v databáze chýba (najprv treba importovať data/*.json).');
        }
        $data = $album['data'];
        $data['fotky'] = $fotky;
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

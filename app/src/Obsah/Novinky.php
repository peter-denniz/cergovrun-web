<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Closure;
use DateTimeImmutable;
use DomainException;
use PDO;
use PDOException;

/**
 * Články Noviniek v adm_obsah (typ novinka).
 *
 * Stavy: koncept (len v administrácii) a zverejnene. Web sa generuje vždy z `data` zverejnených riadkov.
 * Úprava zverejneného článku sa ukladá do stĺpca `koncept`, kým ju niekto nezverejní, takže rozpracovaný text
 * neunikne na web pri zverejnení iného článku. Pracovná verzia = koncept ?? data.
 * Každá zmena zvýši `verzia`; uloženie so starou verziou sa odmietne (súbežná úprava).
 * Stĺpce kluc, datum, ukazka sa prepočítajú z `data` pri každom zápise `data`.
 */
final class Novinky
{
    private readonly Historia $historia;

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(private readonly PDO $db, private readonly Closure $teraz)
    {
        $this->historia = new Historia($db, $teraz);
    }

    /**
     * Zoznam pre administráciu (pracovné verzie), zoradený ako na webe: ukážky na konci, potom dátum zostupne.
     * @return list<array{id:int, stav:string, ma_koncept:bool, nazov:string, datum:string, kategoria:string, ukazka:bool, upravene:string, upravil:string}>
     */
    public function zoznam(string $hladat = '', string $stav = ''): array
    {
        $riadky = $this->db->query("SELECT o.id, o.stav, o.data, o.koncept, o.upravene, COALESCE(NULLIF(p.meno, ''), p.email, '') AS upravil
            FROM adm_obsah o LEFT JOIN adm_pouzivatelia p ON p.id = o.upravil WHERE o.typ = 'novinka' ORDER BY o.poradie, o.id")->fetchAll();
        $hladat = mb_strtolower(trim($hladat));
        $von = [];
        foreach ($riadky as $r) {
            $d = self::dekoduj($r['koncept'] ?? $r['data']);
            $polozka = [
                'id' => (int) $r['id'],
                'stav' => (string) $r['stav'],
                'ma_koncept' => $r['koncept'] !== null,
                'nazov' => (string) ($d['nazov'] ?? ''),
                'datum' => (string) ($d['datum'] ?? ''),
                'kategoria' => (string) ($d['kategoria'] ?? ''),
                'ukazka' => !empty($d['ukazka']),
                'upravene' => (string) $r['upravene'],
                'upravil' => (string) $r['upravil'],
            ];
            if ($stav !== '' && $polozka['stav'] !== $stav) {
                continue;
            }
            if ($hladat !== '' && !str_contains(mb_strtolower($polozka['nazov'] . ' ' . ($d['perex'] ?? '') . ' ' . $polozka['kategoria']), $hladat)) {
                continue;
            }
            $von[] = $polozka;
        }
        usort($von, static fn (array $a, array $b): int => [$a['ukazka'], $b['datum']] <=> [$b['ukazka'], $a['datum']]);
        return $von;
    }

    /**
     * @return array{id:int, stav:string, verzia:int, ma_koncept:bool, data:array<string, mixed>, kluc:string}|null
     */
    public function najdi(int $id): ?array
    {
        $q = $this->db->prepare("SELECT id, stav, verzia, kluc, data, koncept FROM adm_obsah WHERE id = ? AND typ = 'novinka'");
        $q->execute([$id]);
        $r = $q->fetch();
        if ($r === false) {
            return null;
        }
        return [
            'id' => (int) $r['id'],
            'stav' => (string) $r['stav'],
            'verzia' => (int) $r['verzia'],
            'ma_koncept' => $r['koncept'] !== null,
            'data' => self::dekoduj($r['koncept'] ?? $r['data']),
            'kluc' => (string) $r['kluc'],
        ];
    }

    /** Text pracovnej verzie (pre náhľad). */
    public function pracovnaVerzia(int $id): ?string
    {
        $q = $this->db->prepare("SELECT COALESCE(koncept, data) FROM adm_obsah WHERE id = ? AND typ = 'novinka'");
        $q->execute([$id]);
        $v = $q->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /** Nový článok ako koncept, navrchu zoznamu (najnižšie poradie). Vráti id. */
    public function vytvor(array $data, int $kto): int
    {
        $slug = (string) $data['slug'];
        $q = $this->db->prepare("SELECT COUNT(*) FROM adm_obsah WHERE typ = 'novinka' AND kluc = ?");
        $q->execute([$slug]);
        if ((int) $q->fetchColumn() > 0) {
            throw new DomainException('Článok s adresou „' . $slug . '“ už existuje. Zmeňte adresu alebo nadpis.');
        }
        $poradie = (int) $this->db->query("SELECT COALESCE(MIN(poradie), 1) - 1 FROM adm_obsah WHERE typ = 'novinka'")->fetchColumn();
        return $this->historia->zmen(null, 'vytvorenie', $kto, function () use ($slug, $poradie, $data, $kto): int {
            try {
                $this->db->prepare("INSERT INTO adm_obsah (typ, web, kluc, stav, poradie, datum, ukazka, data, upravil, upravene)
                    VALUES ('novinka', 'klub', ?, 'koncept', ?, ?, ?, ?, ?, ?)")
                    ->execute([$slug, $poradie, ...self::odvodene($data), Formatovac::kompaktne($data), $kto, $this->cas()]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    throw new DomainException('Článok s adresou „' . $slug . '“ už existuje.');
                }
                throw $e;
            }
            return (int) $this->db->lastInsertId();
        });
    }

    /**
     * Uloží úpravu: koncept prepíše `data`, zverejnený článok dostane `koncept`. $verzia = verzia, ktorú editor otvoril.
     */
    public function uloz(int $id, array $data, int $verzia, int $kto): void
    {
        $text = Formatovac::kompaktne($data);
        $q = $this->db->prepare("UPDATE adm_obsah SET
                data = IF(stav = 'koncept', ?, data),
                koncept = IF(stav = 'koncept', NULL, ?),
                datum = IF(stav = 'koncept', ?, datum),
                ukazka = IF(stav = 'koncept', ?, ukazka),
                verzia = verzia + 1, upravil = ?, upravene = ?
            WHERE id = ? AND typ = 'novinka' AND verzia = ?");
        [$datum, $ukazka] = self::odvodene($data);
        $this->historia->zmen($id, 'uprava', $kto, function () use ($q, $text, $datum, $ukazka, $kto, $id, $verzia): void {
            $q->execute([$text, $text, $datum, $ukazka, $kto, $this->cas(), $id, $verzia]);
            if ($q->rowCount() === 0) {
                throw new DomainException($this->najdi($id) === null
                    ? 'Článok neexistuje.'
                    : 'Článok medzitým zmenil niekto iný. Otvorte ho znova a zmeny urobte ešte raz.');
            }
        });
    }

    /** Pracovnú verziu dá na web (stav zverejnene). Volá sa v transakcii zverejnenia. */
    public function oznacZverejnene(int $id, int $kto): void
    {
        $this->historia->zmen($id, 'zverejnenie', $kto, fn () => $this->zapisData($id, $kto, "stav = 'zverejnene', zverejnene = ?", [$this->cas()]));
    }

    /** Stiahne článok z webu (stav koncept, pracovná verzia sa zachová). Volá sa v transakcii zverejnenia. */
    public function stiahni(int $id, int $kto): void
    {
        $this->historia->zmen($id, 'stiahnutie', $kto, fn () => $this->zapisData($id, $kto, "stav = 'koncept'", []));
    }

    /** Zahodí neuverejnené zmeny zverejneného článku. */
    public function zahodZmeny(int $id, int $kto): void
    {
        $this->historia->zmen($id, 'zahodenie', $kto, function () use ($id, $kto): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET koncept = NULL, verzia = verzia + 1, upravil = ?, upravene = ?
                WHERE id = ? AND typ = 'novinka' AND koncept IS NOT NULL");
            $q->execute([$kto, $this->cas(), $id]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Článok nemá neuverejnené zmeny.');
            }
        });
    }

    /** Zmaže koncept (zverejnený článok treba najprv stiahnuť z webu). Stav ostane v histórii (dá sa vrátiť). */
    public function zmaz(int $id, ?int $kto = null): void
    {
        $this->historia->zmen($id, 'zmazanie', $kto, function () use ($id): void {
            $q = $this->db->prepare("DELETE FROM adm_obsah WHERE id = ? AND typ = 'novinka' AND stav = 'koncept'");
            $q->execute([$id]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Zmazať sa dá len koncept. Zverejnený článok najprv stiahnite z webu.');
            }
        });
    }

    /** @return array{zverejnene:int, koncept:int, zmeny:int} */
    public function pocty(): array
    {
        $r = $this->db->query("SELECT COALESCE(SUM(stav = 'zverejnene'), 0) z, COALESCE(SUM(stav = 'koncept'), 0) k,
            COALESCE(SUM(koncept IS NOT NULL), 0) n FROM adm_obsah WHERE typ = 'novinka'")->fetch();
        return ['zverejnene' => (int) $r['z'], 'koncept' => (int) $r['k'], 'zmeny' => (int) $r['n']];
    }

    /** @param list<mixed> $parametre */
    private function zapisData(int $id, int $kto, string $nastav, array $parametre): void
    {
        $text = $this->pracovnaVerzia($id);
        if ($text === null) {
            throw new DomainException('Článok neexistuje.');
        }
        $data = self::dekoduj($text);
        [$datum, $ukazka] = self::odvodene($data);
        try {
            $this->db->prepare("UPDATE adm_obsah SET data = ?, koncept = NULL, kluc = ?, datum = ?, ukazka = ?, {$nastav},
                verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ? AND typ = 'novinka'")
                ->execute([$text, (string) ($data['slug'] ?? ''), $datum, $ukazka, ...$parametre, $kto, $this->cas(), $id]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new DomainException('Iný článok už má adresu „' . ($data['slug'] ?? '') . '“.');
            }
            throw $e;
        }
    }

    /** @return array{0:string, 1:int} [datum, ukazka] ako pri importe */
    private static function odvodene(array $data): array
    {
        $datum = $data['datum'] ?? '';
        return [is_string($datum) ? mb_substr($datum, 0, 16) : '', !empty($data['ukazka']) ? 1 : 0];
    }

    /** @return array<string, mixed> */
    private static function dekoduj(string $text): array
    {
        $d = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        return is_array($d) ? $d : [];
    }

    private function cas(): string
    {
        return ($this->teraz)()->format('Y-m-d H:i:s');
    }
}

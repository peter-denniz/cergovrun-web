<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Closure;
use DateTimeImmutable;
use DomainException;
use PDO;
use PDOException;

/**
 * Vlastné stránky z blokov (úprava 8) v adm_obsah, typ `vlastna`: web = klub/hreben/umirak, kľúč = "web/slug",
 * data = {slug, nazov, uvod, bloky}. Pravidlá ako Preteky: stránka vzniká ako koncept (na webe nie je), web sa generuje
 * z `data` zverejnených riadkov, úprava zverejnenej stránky ide do `koncept`, `verzia` chráni pred súbežnou úpravou,
 * každá zmena ide cez Historia (Vrátiť). Export zapíše zverejnené stránky do data/vlastne-stranky.json.
 */
final class VlastneStranky
{
    public const TYP = 'vlastna';
    public const WEBY = ['klub', 'hreben', 'umirak'];
    private const ZMENENA = 'Stránku medzitým zmenil niekto iný. Otvorte ju znova a zmeny urobte ešte raz.';

    private readonly Historia $historia;

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(private readonly PDO $db, private readonly Closure $teraz)
    {
        $this->historia = new Historia($db, $teraz);
    }

    /**
     * Všetky vlastné stránky (aj koncepty) v poradí vytvorenia.
     * @return list<array{id:int, web:string, slug:string, nazov:string, stav:string, ma_koncept:bool, upravene:string, upravil:string}>
     */
    public function zoznam(): array
    {
        $q = $this->db->query("SELECT o.id, o.web, o.data, o.koncept, o.stav, o.upravene, COALESCE(NULLIF(p.meno, ''), p.email, '') AS upravil
            FROM adm_obsah o LEFT JOIN adm_pouzivatelia p ON p.id = o.upravil WHERE o.typ = 'vlastna' ORDER BY o.poradie, o.id");
        $von = [];
        foreach ($q->fetchAll() as $r) {
            $d = self::dekoduj((string) ($r['koncept'] ?? $r['data']));
            $von[] = ['id' => (int) $r['id'], 'web' => (string) $r['web'], 'slug' => (string) ($d['slug'] ?? ''), 'nazov' => (string) ($d['nazov'] ?? ''),
                'stav' => (string) $r['stav'], 'ma_koncept' => $r['koncept'] !== null, 'upravene' => (string) $r['upravene'], 'upravil' => (string) $r['upravil']];
        }
        return $von;
    }

    /**
     * Pracovná verzia stránky (koncept, ak je, inak `data`).
     * @return array{id:int, web:string, kluc:string, slug:string, stav:string, verzia:int, ma_koncept:bool, data:array<string, mixed>}|null
     */
    public function najdi(int $id): ?array
    {
        $q = $this->db->prepare("SELECT id, web, kluc, stav, verzia, data, koncept FROM adm_obsah WHERE id = ? AND typ = 'vlastna'");
        $q->execute([$id]);
        $r = $q->fetch();
        if ($r === false) {
            return null;
        }
        $data = self::dekoduj((string) ($r['koncept'] ?? $r['data']));
        return ['id' => (int) $r['id'], 'web' => (string) $r['web'], 'kluc' => (string) $r['kluc'], 'slug' => (string) ($data['slug'] ?? ''),
            'stav' => (string) $r['stav'], 'verzia' => (int) $r['verzia'], 'ma_koncept' => $r['koncept'] !== null, 'data' => $data];
    }

    /** Text pracovnej verzie pre náhľad. */
    public function pracovna(int $id): ?string
    {
        $q = $this->db->prepare("SELECT COALESCE(koncept, data) FROM adm_obsah WHERE id = ? AND typ = 'vlastna'");
        $q->execute([$id]);
        $t = $q->fetchColumn();
        return is_string($t) ? $t : null;
    }

    /** Nová stránka ako koncept (slug overí volajúci, duplicitu stráži aj jedinečný kľúč). Vráti id. */
    public function vytvor(string $web, string $slug, string $nazov, int $kto): int
    {
        if (!in_array($web, self::WEBY, true)) {
            throw new DomainException('Neznámy web.');
        }
        $data = ['slug' => $slug, 'nazov' => $nazov, 'uvod' => '', 'bloky' => []];
        $poradie = (int) $this->db->query("SELECT COALESCE(MAX(poradie), 0) + 1 FROM adm_obsah WHERE typ = 'vlastna'")->fetchColumn();
        return $this->historia->zmen(null, 'vytvorenie', $kto, function () use ($web, $slug, $poradie, $data, $kto): int {
            try {
                $this->db->prepare("INSERT INTO adm_obsah (typ, web, kluc, stav, poradie, datum, data, upravil, upravene)
                    VALUES ('vlastna', ?, ?, 'koncept', ?, '', ?, ?, ?)")
                    ->execute([$web, $web . '/' . $slug, $poradie, Formatovac::kompaktne($data), $kto, $this->cas()]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    throw new DomainException('Stránka s adresou „' . $slug . '“ na tomto webe už existuje.');
                }
                throw $e;
            }
            return (int) $this->db->lastInsertId();
        });
    }

    /**
     * Uloží obsah (nazov, uvod, bloky; slug ostáva): koncept prepíše `data`, zverejnená stránka dostane `koncept`.
     * @param array<string, mixed> $data
     */
    public function uloz(int $id, array $data, int $verzia, int $kto): void
    {
        $stary = $this->najdi($id);
        if ($stary === null) {
            throw new DomainException('Stránka neexistuje.');
        }
        $text = Formatovac::kompaktne(['slug' => $stary['slug']] + $data);
        $this->historia->zmen($id, 'uprava', $kto, function () use ($id, $text, $verzia, $kto): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET data = IF(stav = 'koncept', ?, data), koncept = IF(stav = 'koncept', NULL, ?),
                verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ? AND typ = 'vlastna' AND verzia = ?");
            $q->execute([$text, $text, $kto, $this->cas(), $id, $verzia]);
            if ($q->rowCount() === 0) {
                throw new DomainException(self::ZMENENA);
            }
        });
    }

    /** Pracovnú verziu dá na web. Volá sa v transakcii zverejnenia. */
    public function oznacZverejnene(int $id, int $kto): void
    {
        $this->historia->zmen($id, 'zverejnenie', $kto, function () use ($id, $kto): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET data = COALESCE(koncept, data), koncept = NULL, stav = 'zverejnene', zverejnene = ?,
                verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ? AND typ = 'vlastna'");
            $q->execute([$this->cas(), $kto, $this->cas(), $id]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Stránka neexistuje.');
            }
        });
    }

    /** Zahodí neuverejnené zmeny zverejnenej stránky. */
    public function zahodZmeny(int $id, int $kto): void
    {
        $this->historia->zmen($id, 'zahodenie', $kto, function () use ($id, $kto): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET koncept = NULL, verzia = verzia + 1, upravil = ?, upravene = ?
                WHERE id = ? AND typ = 'vlastna' AND koncept IS NOT NULL");
            $q->execute([$kto, $this->cas(), $id]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Stránka nemá neuverejnené zmeny.');
            }
        });
    }

    /** Skryje zverejnenú stránku z webu (späť na koncept, pracovná verzia ostane). Volá sa v transakcii zverejnenia. */
    public function stiahni(int $id, int $kto): void
    {
        $this->historia->zmen($id, 'stiahnutie', $kto, function () use ($id, $kto): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET data = COALESCE(koncept, data), koncept = NULL, stav = 'koncept', verzia = verzia + 1,
                upravil = ?, upravene = ? WHERE id = ? AND typ = 'vlastna' AND stav = 'zverejnene'");
            $q->execute([$kto, $this->cas(), $id]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Skryť sa dá len zverejnená stránka.');
            }
        });
    }

    /** Zmaže stránku (zverejnenú v transakcii zverejnenia); stav ostane v Histórii. */
    public function zmaz(int $id, int $kto): void
    {
        $this->historia->zmen($id, 'zmazanie', $kto, function () use ($id): void {
            $q = $this->db->prepare("DELETE FROM adm_obsah WHERE id = ? AND typ = 'vlastna'");
            $q->execute([$id]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Stránka neexistuje.');
            }
        });
    }

    /** Zmení adresu (slug v kľúči, v `data` aj v koncepte). Zverejnenú volať v transakcii zverejnenia. */
    public function zmenAdresu(int $id, string $slug, int $verzia, int $kto): void
    {
        $this->historia->zmen($id, 'uprava', $kto, function () use ($id, $slug, $verzia, $kto): void {
            $q = $this->db->prepare("SELECT web, data, koncept FROM adm_obsah WHERE id = ? AND typ = 'vlastna' AND verzia = ? FOR UPDATE");
            $q->execute([$id, $verzia]);
            $r = $q->fetch();
            if ($r === false) {
                throw new DomainException(self::ZMENENA);
            }
            $nove = static fn (?string $t): ?string => $t === null ? null : Formatovac::kompaktne(['slug' => $slug] + self::dekoduj($t));
            try {
                $this->db->prepare("UPDATE adm_obsah SET kluc = ?, data = ?, koncept = ?, verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ?")
                    ->execute([$r['web'] . '/' . $slug, $nove((string) $r['data']), $nove($r['koncept'] === null ? null : (string) $r['koncept']),
                        $kto, $this->cas(), $id]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    throw new DomainException('Stránka s adresou „' . $slug . '“ na tomto webe už existuje.');
                }
                throw $e;
            }
        });
    }

    /** @return list<string> slugy vlastných stránok webu (aj konceptov) */
    public function slugy(string $web): array
    {
        $q = $this->db->prepare("SELECT kluc FROM adm_obsah WHERE typ = 'vlastna' AND web = ? ORDER BY id");
        $q->execute([$web]);
        return array_map(static fn (string $k): string => substr($k, strlen($web) + 1), array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Zverejnené stránky pre menu: [kľúč položky menu „vlastna:<id>“ => názov (web)].
     * @return array<string, string>
     */
    public function preMenu(): array
    {
        $von = [];
        foreach ($this->zoznam() as $s) {
            if ($s['stav'] === 'zverejnene') {
                $von['vlastna:' . $s['id']] = ($s['nazov'] !== '' ? $s['nazov'] : $s['slug']) . ' (' . $s['web'] . '/' . $s['slug'] . '/)';
            }
        }
        return $von;
    }

    /** @return array{zverejnene:int, zmeny:int} */
    public function pocty(): array
    {
        $r = $this->db->query("SELECT COALESCE(SUM(stav = 'zverejnene'), 0) z, COALESCE(SUM(koncept IS NOT NULL OR stav = 'koncept'), 0) n
            FROM adm_obsah WHERE typ = 'vlastna'")->fetch();
        return ['zverejnene' => (int) $r['z'], 'zmeny' => (int) $r['n']];
    }

    /**
     * Zverejnené stránky (a stránky z $navyse s ich pracovnou verziou, náhľad) pre data/vlastne-stranky.json.
     * @param array<int, string> $navyse
     * @return list<array<string, mixed>>
     */
    public static function export(PDO $db, array $navyse = []): array
    {
        $ids = array_map('intval', array_keys($navyse));
        $q = $db->prepare("SELECT id, web, data FROM adm_obsah WHERE typ = 'vlastna' AND (stav = 'zverejnene'"
            . ($ids === [] ? '' : ' OR id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')') . ') ORDER BY poradie, id');
        $q->execute($ids);
        $von = [];
        foreach ($q->fetchAll() as $r) {
            $id = (int) $r['id'];
            $von[] = ['id' => $id, 'web' => (string) $r['web']] + self::dekoduj(array_key_exists($id, $navyse) ? $navyse[$id] : (string) $r['data']);
        }
        return $von;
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

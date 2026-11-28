<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Closure;
use DateTimeImmutable;
use DomainException;
use PDO;
use PDOException;

/**
 * Upravené texty stránok webov (Stránky v administrácii) v adm_obsah, typ `stranka`, kľúč = "web/vystup"
 * (napr. klub/klub/index.html). Riadok vzniká pri prvom uložení; stránka bez riadka má predvolené texty
 * (stranky/polia.json, stranky.json, data/klub.json). Rovnaké pravidlá ako Preteky: web sa generuje z `data` zverejnených
 * riadkov, úprava zverejnenej stránky ide do `koncept` a na web sa dostane až po Zverejniť, `verzia` chráni pred
 * súbežnou úpravou, každá zmena ide cez Historia (Vrátiť). Zahodenie zmien nikdy nezverejnenej stránky riadok zmaže.
 *
 * `data` je objekt {pole: hodnota} len s prepismi, ktoré sa líšia od predvolených; polia z data/klub.json sú
 * pod kľúčom `_klub` ako vnorený objekt tvaru klub.json (napr. {"kontakt": {"meno": "…"}}), ktorý Export vloží do klub.json.
 */
final class Stranky
{
    public const TYP = 'stranka';
    public const KLUB = '_klub';

    private readonly Historia $historia;

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(private readonly PDO $db, private readonly Closure $teraz)
    {
        $this->historia = new Historia($db, $teraz);
    }

    /**
     * Riadky upravených stránok podľa kľúča "web/vystup".
     * @return array<string, array{id:int, stav:string, ma_koncept:bool, upravene:string, upravil:string}>
     */
    public function riadky(): array
    {
        $q = $this->db->query("SELECT o.id, o.kluc, o.stav, o.koncept, o.upravene, COALESCE(NULLIF(p.meno, ''), p.email, '') AS upravil
            FROM adm_obsah o LEFT JOIN adm_pouzivatelia p ON p.id = o.upravil WHERE o.typ = 'stranka' ORDER BY o.kluc");
        $von = [];
        foreach ($q->fetchAll() as $r) {
            $von[(string) $r['kluc']] = ['id' => (int) $r['id'], 'stav' => (string) $r['stav'], 'ma_koncept' => $r['koncept'] !== null,
                'upravene' => (string) $r['upravene'], 'upravil' => (string) $r['upravil']];
        }
        return $von;
    }

    /**
     * Pracovná verzia stránky (koncept, ak je, inak zverejnená); null = stránka nemá žiadne úpravy.
     * @return array{id:int, kluc:string, stav:string, verzia:int, ma_koncept:bool, data:array<string, mixed>}|null
     */
    public function najdi(string $kluc): ?array
    {
        $q = $this->db->prepare("SELECT id, kluc, stav, verzia, data, koncept FROM adm_obsah WHERE typ = 'stranka' AND kluc = ?");
        $q->execute([$kluc]);
        $r = $q->fetch();
        return $r === false ? null : [
            'id' => (int) $r['id'], 'kluc' => (string) $r['kluc'], 'stav' => (string) $r['stav'], 'verzia' => (int) $r['verzia'],
            'ma_koncept' => $r['koncept'] !== null, 'data' => self::dekoduj((string) ($r['koncept'] ?? $r['data'])),
        ];
    }

    /** Kľúč stránky podľa id riadka (odkaz z Histórie); null = riadok neexistuje. */
    public function kluc(int $id): ?string
    {
        $q = $this->db->prepare("SELECT kluc FROM adm_obsah WHERE id = ? AND typ = 'stranka'");
        $q->execute([$id]);
        $k = $q->fetchColumn();
        return is_string($k) ? $k : null;
    }

    /**
     * Zverejnený obsah klubu (data/klub.json) ako základ polí O klube; [] ak v DB nie je.
     * @return array<string, mixed>
     */
    public function klubZaklad(): array
    {
        $t = $this->db->query("SELECT data FROM adm_obsah WHERE typ = 'klub' AND kluc = 'klub'")->fetchColumn();
        return is_string($t) ? self::dekoduj($t) : [];
    }

    /** Text pracovnej verzie pre náhľad. */
    public function pracovna(int $id): ?string
    {
        $q = $this->db->prepare("SELECT COALESCE(koncept, data) FROM adm_obsah WHERE id = ? AND typ = 'stranka'");
        $q->execute([$id]);
        $t = $q->fetchColumn();
        return is_string($t) ? $t : null;
    }

    /**
     * Uloží úpravu: nikdy nezverejnená stránka prepíše `data`, zverejnená dostane `koncept`. $verzia = verzia, ktorú editor otvoril
     * (0 = stránka riadok ešte nemala). Vráti id riadka.
     * @param array<string, mixed> $data
     */
    public function uloz(string $web, string $kluc, array $data, int $verzia, int $kto): int
    {
        $text = Formatovac::kompaktne($data === [] ? new \stdClass() : $data);
        $stary = $this->najdi($kluc);
        if ($stary === null) {
            if ($verzia !== 0) {
                throw new DomainException('Stránku medzitým zmenil niekto iný. Otvorte ju znova a zmeny urobte ešte raz.');
            }
            return $this->historia->zmen(null, 'vytvorenie', $kto, function () use ($web, $kluc, $text, $kto): int {
                try {
                    $this->db->prepare("INSERT INTO adm_obsah (typ, web, kluc, stav, poradie, datum, data, upravil, upravene)
                        VALUES ('stranka', ?, ?, 'koncept', 0, '', ?, ?, ?)")->execute([$web, $kluc, $text, $kto, $this->cas()]);
                } catch (PDOException $e) {
                    if ($e->getCode() === '23000') {
                        throw new DomainException('Stránku medzitým zmenil niekto iný. Otvorte ju znova a zmeny urobte ešte raz.');
                    }
                    throw $e;
                }
                return (int) $this->db->lastInsertId();
            });
        }
        $id = $stary['id'];
        $this->historia->zmen($id, 'uprava', $kto, function () use ($id, $text, $verzia, $kto): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET data = IF(stav = 'koncept', ?, data), koncept = IF(stav = 'koncept', NULL, ?),
                verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ? AND typ = 'stranka' AND verzia = ?");
            $q->execute([$text, $text, $kto, $this->cas(), $id, $verzia]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Stránku medzitým zmenil niekto iný. Otvorte ju znova a zmeny urobte ešte raz.');
            }
        });
        return $id;
    }

    /** Pracovnú verziu dá na web. Volá sa v transakcii zverejnenia. */
    public function oznacZverejnene(int $id, int $kto): void
    {
        $this->historia->zmen($id, 'zverejnenie', $kto, function () use ($id, $kto): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET data = COALESCE(koncept, data), koncept = NULL, stav = 'zverejnene', zverejnene = ?,
                verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ? AND typ = 'stranka'");
            $q->execute([$this->cas(), $kto, $this->cas(), $id]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Stránka nemá žiadne úpravy.');
            }
        });
    }

    /** Zahodí neuverejnené zmeny; stránka, ktorá nebola nikdy zverejnená, sa vráti na predvolené texty (riadok sa zmaže). */
    public function zahodZmeny(int $id, int $kto): void
    {
        $r = $this->db->prepare("SELECT stav, koncept FROM adm_obsah WHERE id = ? AND typ = 'stranka'");
        $r->execute([$id]);
        $riadok = $r->fetch();
        if ($riadok === false) {
            throw new DomainException('Stránka nemá žiadne úpravy.');
        }
        if ($riadok['stav'] === 'koncept') {
            $this->historia->zmen($id, 'zmazanie', $kto, function () use ($id): void {
                $this->db->prepare("DELETE FROM adm_obsah WHERE id = ? AND typ = 'stranka' AND stav = 'koncept'")->execute([$id]);
            });
            return;
        }
        $this->historia->zmen($id, 'zahodenie', $kto, function () use ($id, $kto): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET koncept = NULL, verzia = verzia + 1, upravil = ?, upravene = ?
                WHERE id = ? AND typ = 'stranka' AND koncept IS NOT NULL");
            $q->execute([$kto, $this->cas(), $id]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Stránka nemá neuverejnené zmeny.');
            }
        });
    }

    /** @return array{zverejnene:int, zmeny:int} zverejnené upravené stránky a stránky s neuverejnenými zmenami (aj nikdy nezverejnené) */
    public function pocty(): array
    {
        $r = $this->db->query("SELECT COALESCE(SUM(stav = 'zverejnene'), 0) z, COALESCE(SUM(koncept IS NOT NULL OR stav = 'koncept'), 0) n
            FROM adm_obsah WHERE typ = 'stranka'")->fetch();
        return ['zverejnene' => (int) $r['z'], 'zmeny' => (int) $r['n']];
    }

    /**
     * Prepisy zverejnených stránok (a stránok z $navyse) pre export: texty.json a prepisy klub.json.
     * @param array<int, string> $navyse [id => text pracovnej verzie] (náhľad)
     * @return array{0: array<string, array<string, array<string, mixed>>>, 1: array<string, mixed>} [texty {web: {vystup: {pole: hodnota}}}, klub]
     */
    public static function export(PDO $db, array $navyse = []): array
    {
        $ids = array_map('intval', array_keys($navyse));
        $q = $db->prepare("SELECT id, web, kluc, data FROM adm_obsah WHERE typ = 'stranka' AND (stav = 'zverejnene'"
            . ($ids === [] ? '' : ' OR id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')') . ') ORDER BY kluc');
        $q->execute($ids);
        $texty = [];
        $klub = [];
        foreach ($q->fetchAll() as $r) {
            $data = self::dekoduj(array_key_exists((int) $r['id'], $navyse) ? $navyse[(int) $r['id']] : (string) $r['data']);
            $vystup = substr((string) $r['kluc'], strlen((string) $r['web']) + 1);
            $prepisy = array_filter($data, static fn (mixed $v, string|int $k): bool => $k !== self::KLUB && is_string($v) && $v !== '', ARRAY_FILTER_USE_BOTH);
            if ($prepisy !== []) {
                $texty[(string) $r['web']][$vystup] = $prepisy;
            }
            if (is_array($data[self::KLUB] ?? null)) {
                $klub = array_replace_recursive($klub, $data[self::KLUB]);
            }
        }
        return [$texty, $klub];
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

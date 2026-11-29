<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Closure;
use DateTimeImmutable;
use DomainException;
use PDO;
use PDOException;

/**
 * Preteky v adm_obsah (typ pretek, kľúč = slug webu). Rovnaké pravidlá ako Novinky a Galéria: web sa generuje z `data`
 * (a `data_en`) zverejnených riadkov, úprava zverejneného preteku ide do `koncept` (a `koncept_en`) a na web sa dostane
 * až po Zverejniť; `verzia` chráni pred súbežnou úpravou. Preteky s vlastným webom (kľúč v stranky.json: hreben, umirak)
 * sa nemažú ani neskrývajú; nové preteky (krok 5 úprav) vznikajú ako koncept, dajú sa skryť a zmazať.
 */
final class Preteky
{
    private readonly Historia $historia;

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(private readonly PDO $db, private readonly Closure $teraz)
    {
        $this->historia = new Historia($db, $teraz);
    }

    /**
     * @return list<array{id:int, kluc:string, stav:string, ma_koncept:bool, nazov:string, datum:string, upravene:string, upravil:string}>
     */
    public function zoznam(): array
    {
        $riadky = $this->db->query("SELECT o.id, o.kluc, o.stav, o.data, o.koncept, o.upravene, COALESCE(NULLIF(p.meno, ''), p.email, '') AS upravil
            FROM adm_obsah o LEFT JOIN adm_pouzivatelia p ON p.id = o.upravil WHERE o.typ = 'pretek' ORDER BY o.poradie, o.id")->fetchAll();
        $von = [];
        foreach ($riadky as $r) {
            $d = self::dekoduj((string) ($r['koncept'] ?? $r['data']));
            $von[] = [
                'id' => (int) $r['id'], 'kluc' => (string) $r['kluc'], 'stav' => (string) $r['stav'],
                'ma_koncept' => $r['koncept'] !== null, 'nazov' => (string) ($d['nazov'] ?? ''),
                'datum' => (string) ($d['datum'] ?? ''), 'upravene' => (string) $r['upravene'], 'upravil' => (string) $r['upravil'],
            ];
        }
        return $von;
    }

    /**
     * Pracovná verzia (koncept, ak je, inak zverejnená).
     * @return array{id:int, kluc:string, stav:string, verzia:int, ma_koncept:bool, data:array<string, mixed>, data_en:array<string, mixed>|null}|null
     */
    public function najdi(int $id): ?array
    {
        $q = $this->db->prepare("SELECT id, kluc, stav, verzia, data, koncept, data_en, koncept_en FROM adm_obsah WHERE id = ? AND typ = 'pretek'");
        $q->execute([$id]);
        $r = $q->fetch();
        if ($r === false) {
            return null;
        }
        $en = $r['koncept'] !== null ? $r['koncept_en'] : $r['data_en'];
        $enData = $en === null ? null : self::dekoduj((string) $en);
        return [
            'id' => (int) $r['id'], 'kluc' => (string) $r['kluc'], 'stav' => (string) $r['stav'], 'verzia' => (int) $r['verzia'],
            'ma_koncept' => $r['koncept'] !== null, 'data' => self::dekoduj((string) ($r['koncept'] ?? $r['data'])),
            'data_en' => $enData === [] ? null : $enData,
        ];
    }

    /**
     * Texty pracovnej verzie pre náhľad: [SK, EN alebo null].
     * @return array{0:string, 1:?string}|null
     */
    public function pracovneVerzie(int $id): ?array
    {
        $q = $this->db->prepare("SELECT COALESCE(koncept, data) AS sk, IF(koncept IS NOT NULL, koncept_en, data_en) AS en
            FROM adm_obsah WHERE id = ? AND typ = 'pretek'");
        $q->execute([$id]);
        $r = $q->fetch();
        return $r === false ? null : [(string) $r['sk'], $r['en'] === null ? null : (string) $r['en']];
    }

    /**
     * Uloží úpravu: koncept prepíše `data`, zverejnený pretek dostane `koncept`. $dataEn = null znamená, že pretek
     * nemá anglickú verziu a EN stĺpce sa nemenia. $verzia = verzia, ktorú editor otvoril.
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $dataEn
     * @param list<array<int, int|float>>|null $trat body vlastnej trate preteku z GPX (GpxTrasa); uložia sa ako trať s kľúčom
     *   = slug preteku v tej istej transakcii (nový riadok je koncept, zverejnená trať dostane koncept)
     */
    public function uloz(int $id, array $data, ?array $dataEn, int $verzia, int $kto, ?array $trat = null): void
    {
        $text = Formatovac::kompaktne($data);
        $datum = self::datum($data);
        $sql = "UPDATE adm_obsah SET data = IF(stav = 'koncept', ?, data), koncept = IF(stav = 'koncept', NULL, ?),
                datum = IF(stav = 'koncept', ?, datum)";
        $parametre = [$text, $text, $datum];
        if ($dataEn !== null) {
            $en = Formatovac::kompaktne($dataEn);
            $sql .= ", data_en = IF(stav = 'koncept', ?, data_en), koncept_en = IF(stav = 'koncept', NULL, ?)";
            array_push($parametre, $en, $en);
        }
        $sql .= ', verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ? AND typ = \'pretek\' AND verzia = ?';
        array_push($parametre, $kto, $this->cas(), $id, $verzia);
        $q = $this->db->prepare($sql);
        $this->historia->zmen($id, 'uprava', $kto, function () use ($q, $parametre, $id, $trat, $kto): void {
            $q->execute($parametre);
            if ($q->rowCount() === 0) {
                throw new DomainException($this->najdi($id) === null
                    ? 'Pretek neexistuje.'
                    : 'Pretek medzitým zmenil niekto iný. Otvorte ho znova a zmeny urobte ešte raz.');
            }
            if ($trat !== null) {
                $this->ulozTrat($this->kluc($id), $trat, $kto);
            }
        });
    }

    /**
     * Vlastná trať preteku (riadok typu trat s kľúčom = slug preteku). Rovnaké pravidlá ako pretek: nový riadok je koncept
     * (do trate.json sa dostane pri zverejnení preteku), zverejnená trať dostane `koncept`, nezverejnená sa prepíše.
     * Ak je pracovná verzia už rovnaká, nič sa nemení (ani verzia). Volá sa v transakcii zmeny preteku.
     * @param list<array<int, int|float>> $body
     */
    private function ulozTrat(string $kluc, array $body, int $kto): void
    {
        $text = Formatovac::kompaktne($body);
        $q = $this->db->prepare("SELECT id, stav, data, koncept FROM adm_obsah WHERE typ = 'trat' AND kluc = ? FOR UPDATE");
        $q->execute([$kluc]);
        $r = $q->fetch();
        if ($r === false) {
            $poradie = (int) $this->db->query("SELECT COALESCE(MAX(poradie), 0) + 1 FROM adm_obsah WHERE typ = 'trat'")->fetchColumn();
            $this->db->prepare("INSERT INTO adm_obsah (typ, web, kluc, stav, poradie, data, upravil, upravene) VALUES ('trat', ?, ?, 'koncept', ?, ?, ?, ?)")
                ->execute([$kluc, $kluc, $poradie, $text, $kto, $this->cas()]);
            return;
        }
        if ((string) ($r['koncept'] ?? $r['data']) === $text) {
            return;
        }
        if ($r['stav'] === 'koncept') {
            $nastav = 'data = ?, koncept = NULL';
        } else {
            $nastav = $text === (string) $r['data'] ? 'koncept = NULL' : 'koncept = ?';
        }
        $parametre = str_contains($nastav, '?') ? [$text] : [];
        $this->db->prepare("UPDATE adm_obsah SET {$nastav}, verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ?")
            ->execute([...$parametre, $kto, $this->cas(), (int) $r['id']]);
    }

    /** Dá na web vlastnú trať preteku (ak má nezverejnenú verziu). Volá sa v transakcii zverejnenia preteku. */
    private function zverejniTrat(string $kluc, int $kto): void
    {
        $this->db->prepare("UPDATE adm_obsah SET data = COALESCE(koncept, data), koncept = NULL, stav = 'zverejnene', zverejnene = ?,
                verzia = verzia + 1, upravil = ?, upravene = ? WHERE typ = 'trat' AND kluc = ? AND (stav = 'koncept' OR koncept IS NOT NULL)")
            ->execute([$this->cas(), $kto, $this->cas(), $kluc]);
    }

    /**
     * Pracovná verzia vlastnej trate preteku pre náhľad: [id => text] (prázdne, ak pretek vlastnú trať nemá).
     * @return array<int, string>
     */
    public function pracovnaTrat(string $kluc): array
    {
        $q = $this->db->prepare("SELECT id, COALESCE(koncept, data) AS text FROM adm_obsah WHERE typ = 'trat' AND kluc = ?");
        $q->execute([$kluc]);
        $r = $q->fetch();
        return $r === false ? [] : [(int) $r['id'] => (string) $r['text']];
    }

    private function kluc(int $id): string
    {
        $q = $this->db->prepare("SELECT kluc FROM adm_obsah WHERE id = ? AND typ = 'pretek'");
        $q->execute([$id]);
        return (string) $q->fetchColumn();
    }

    /** Pracovnú verziu (SK aj EN) dá na web. Volá sa v transakcii zverejnenia. */
    public function oznacZverejnene(int $id, int $kto): void
    {
        $verzie = $this->pracovneVerzie($id);
        if ($verzie === null) {
            throw new DomainException('Pretek neexistuje.');
        }
        $this->historia->zmen($id, 'zverejnenie', $kto, function () use ($verzie, $kto, $id): void {
            $this->db->prepare("UPDATE adm_obsah SET data = COALESCE(koncept, data), koncept = NULL,
                    data_en = COALESCE(koncept_en, data_en), koncept_en = NULL, datum = ?, stav = 'zverejnene', zverejnene = ?,
                    verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ? AND typ = 'pretek'")
                ->execute([self::datum(self::dekoduj($verzie[0])), $this->cas(), $kto, $this->cas(), $id]);
            $this->zverejniTrat($this->kluc($id), $kto);
        });
    }

    /** Zahodí neuverejnené zmeny zverejneného preteku (SK aj EN). */
    public function zahodZmeny(int $id, int $kto): void
    {
        $this->historia->zmen($id, 'zahodenie', $kto, function () use ($kto, $id): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET koncept = NULL, koncept_en = NULL, verzia = verzia + 1, upravil = ?, upravene = ?
                WHERE id = ? AND typ = 'pretek' AND koncept IS NOT NULL");
            $q->execute([$kto, $this->cas(), $id]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Pretek nemá neuverejnené zmeny.');
            }
            // neuverejnená úprava vlastnej trate preteku sa zahodí spolu s ním (nezverejnený riadok trate ostane ako koncept)
            $this->db->prepare("UPDATE adm_obsah SET koncept = NULL, verzia = verzia + 1, upravil = ?, upravene = ?
                WHERE typ = 'trat' AND kluc = ? AND koncept IS NOT NULL")->execute([$kto, $this->cas(), $this->kluc($id)]);
        });
    }

    /**
     * Nový pretek (krok 5 úprav) ako koncept, na koniec zoznamu (poradie MAX+1: prvé dva preteky kreslí pozadie webu).
     * Slug overí volajúci (NovyPretek::chybaSlugu); duplicitu stráži aj jedinečný kľúč. Vráti id.
     * @param array<string, mixed> $data
     */
    public function vytvor(string $slug, array $data, int $kto): int
    {
        $data['slug'] = $slug;
        $poradie = (int) $this->db->query("SELECT COALESCE(MAX(poradie), 0) + 1 FROM adm_obsah WHERE typ = 'pretek'")->fetchColumn();
        return $this->historia->zmen(null, 'vytvorenie', $kto, function () use ($slug, $poradie, $data, $kto): int {
            try {
                $this->db->prepare("INSERT INTO adm_obsah (typ, web, kluc, stav, poradie, datum, data, upravil, upravene)
                    VALUES ('pretek', ?, ?, 'koncept', ?, ?, ?, ?, ?)")
                    ->execute([$slug, $slug, $poradie, self::datum($data), Formatovac::kompaktne($data), $kto, $this->cas()]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    throw new DomainException('Pretek s adresou „' . $slug . '“ už existuje.');
                }
                throw $e;
            }
            return (int) $this->db->lastInsertId();
        });
    }

    /**
     * Skryje zverejnený pretek z webu: stav koncept, pracovná verzia (aj neuverejnené zmeny) ostane. Volá sa v transakcii
     * zverejnenia. Preteky s vlastným webom ($chranene, kľúče v stranky.json) sa skryť nedajú.
     * @param list<string> $chranene
     */
    public function stiahni(int $id, int $kto, array $chranene): void
    {
        $this->historia->zmen($id, 'stiahnutie', $kto, function () use ($id, $kto, $chranene): void {
            $q = $this->db->prepare("UPDATE adm_obsah SET data = COALESCE(koncept, data), koncept = NULL,
                    data_en = COALESCE(koncept_en, data_en), koncept_en = NULL, stav = 'koncept', verzia = verzia + 1, upravil = ?, upravene = ?
                WHERE id = ? AND typ = 'pretek' AND stav = 'zverejnene'" . self::mimo($chranene));
            $q->execute([$kto, $this->cas(), $id, ...$chranene]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Skryť sa dá len zverejnený pretek pridaný v administrácii.');
            }
        });
    }

    /**
     * Zmaže pretek pridaný v administrácii (aj zverejnený: volá sa v transakcii zverejnenia, web sa vygeneruje bez neho).
     * Stav ostane v histórii (dá sa vrátiť). Preteky s vlastným webom ($chranene) sa zmazať nedajú.
     * @param list<string> $chranene
     */
    public function zmaz(int $id, int $kto, array $chranene): void
    {
        $this->historia->zmen($id, 'zmazanie', $kto, function () use ($id, $chranene): void {
            $q = $this->db->prepare("DELETE FROM adm_obsah WHERE id = ? AND typ = 'pretek'" . self::mimo($chranene));
            $q->execute([$id, ...$chranene]);
            if ($q->rowCount() === 0) {
                throw new DomainException('Zmazať sa dá len pretek pridaný v administrácii.');
            }
        });
    }

    /** @return list<string> slugy všetkých pretekov v DB (aj konceptov) */
    public function slugy(): array
    {
        return array_map('strval', $this->db->query("SELECT kluc FROM adm_obsah WHERE typ = 'pretek' ORDER BY poradie, id")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> adresy vlastných stránok webu klubu (aj konceptov): nový pretek je tiež v <klub>/<slug>/ */
    public function slugyVlastnychKlubu(): array
    {
        return array_map(static fn (string $k): string => substr($k, 5),
            array_map('strval', $this->db->query("SELECT kluc FROM adm_obsah WHERE typ = 'vlastna' AND web = 'klub'")->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Kľúče trás (trate.json) v DB, ktoré smie pretek použiť: zverejnené a jeho vlastná ($vlastna = slug preteku, aj ako koncept).
     * Nezverejnená trať iného preteku sa neponúka, lebo by sa jeho zverejnením na web nedostala.
     * @return list<string>
     */
    public function trasy(?string $vlastna = null): array
    {
        $q = $this->db->prepare("SELECT kluc FROM adm_obsah WHERE typ = 'trat' AND (stav = 'zverejnene' OR kluc = ?) ORDER BY poradie, id");
        $q->execute([$vlastna ?? '']);
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<string> $chranene */
    private static function mimo(array $chranene): string
    {
        return $chranene === [] ? '' : ' AND kluc NOT IN (' . implode(',', array_fill(0, count($chranene), '?')) . ')';
    }

    /** @return array{zverejnene:int, zmeny:int} */
    public function pocty(): array
    {
        $r = $this->db->query("SELECT COALESCE(SUM(stav = 'zverejnene'), 0) z, COALESCE(SUM(koncept IS NOT NULL), 0) n
            FROM adm_obsah WHERE typ = 'pretek'")->fetch();
        return ['zverejnene' => (int) $r['z'], 'zmeny' => (int) $r['n']];
    }

    /** @param array<string, mixed> $data */
    private static function datum(array $data): string
    {
        $d = $data['datum'] ?? '';
        return is_string($d) ? mb_substr($d, 0, 16) : '';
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

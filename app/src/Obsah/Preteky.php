<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Closure;
use DateTimeImmutable;
use DomainException;
use PDO;

/**
 * Preteky v adm_obsah (typ pretek, kľúč = slug webu). Rovnaké pravidlá ako Novinky a Galéria: web sa generuje z `data`
 * (a `data_en`) zverejnených riadkov, úprava zverejneného preteku ide do `koncept` (a `koncept_en`) a na web sa dostane
 * až po Zverejniť; `verzia` chráni pred súbežnou úpravou. Preteky sa nevytvárajú ani nemažú (dva webe, slug = web).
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
     */
    public function uloz(int $id, array $data, ?array $dataEn, int $verzia, int $kto): void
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
        $this->historia->zmen($id, 'uprava', $kto, function () use ($q, $parametre, $id): void {
            $q->execute($parametre);
            if ($q->rowCount() === 0) {
                throw new DomainException($this->najdi($id) === null
                    ? 'Pretek neexistuje.'
                    : 'Pretek medzitým zmenil niekto iný. Otvorte ho znova a zmeny urobte ešte raz.');
            }
        });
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
        });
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

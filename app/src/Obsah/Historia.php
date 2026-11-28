<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Closure;
use DateTimeImmutable;
use DomainException;
use PDO;
use PDOException;
use Throwable;

/**
 * História zmien obsahu (krok 9) – jediné miesto, kde sa zapisuje adm_historia pre adm_obsah (záznamy entity „nastavenia“ píše Obsah\Nastavenia, krok 11).
 *
 * zmen() vykoná zmenu riadku adm_obsah a zapíše stav riadku **pred** ňou v tej istej transakcii (vlastnej, ak volajúci
 * žiadnu nemá; Zverejnenie::zverejni už transakciu má). Chyba zmeny (napr. stará verzia) = žiadny záznam.
 * Stav pred = pôvodné hodnoty stĺpcov ako v DB (data, koncept … ako reťazce), takže Vrátiť obnoví bajtovo ten istý text.
 *
 * vrat() obnoví stav pred zvolenou zmenou ako novú zmenu (akcia vratenie, tiež v histórii, dá sa znova vrátiť).
 * Kontroluje verziu (súbežná úprava) a to, že obnovený obsah nepoužíva fotky/súbory, ktoré sa medzitým zmazali.
 * Web po vrátení znova zverejní volajúci (HistoriaAkcie cez Zverejnenie::zverejni, v tej istej transakcii).
 */
final class Historia
{
    public const ENTITA = 'obsah';

    /** Stĺpce adm_obsah, ktoré sa ukladajú a obnovujú (id, verzia, upravil, upravene nie). */
    public const STLPCE = ['typ', 'web', 'kluc', 'stav', 'poradie', 'datum', 'ukazka', 'data', 'data_en', 'koncept', 'koncept_en', 'zverejnene'];

    public const AKCIE = [
        'vytvorenie' => 'vytvorenie',
        'uprava' => 'úprava (uloženie)',
        'zverejnenie' => 'zverejnenie',
        'stiahnutie' => 'stiahnutie z webu',
        'zahodenie' => 'zahodenie zmien',
        'zmazanie' => 'zmazanie',
        'vratenie' => 'vrátenie',
    ];

    /** Typy obsahu, ktoré sa upravujú v administrácii (a teda majú históriu). */
    public const TYPY = ['novinka' => 'Článok', 'pretek' => 'Pretek', 'album' => 'Galéria', 'stranka' => 'Stránka', 'vlastna' => 'Vlastná stránka'];

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(private readonly PDO $db, private readonly Closure $teraz)
    {
    }

    /**
     * Vykoná $zmena a zapíše záznam histórie. $id = null: nová položka, $zmena vráti jej id (stav pred = žiadny).
     * @template T
     * @param Closure(): T $zmena
     * @return T
     */
    public function zmen(?int $id, string $akcia, ?int $kto, Closure $zmena, ?int $vrateneZ = null): mixed
    {
        if (!isset(self::AKCIE[$akcia])) {
            throw new DomainException('Neznáma akcia histórie: ' . $akcia);
        }
        return self::transakcia($this->db, function () use ($id, $akcia, $kto, $zmena, $vrateneZ): mixed {
            $pred = $id === null ? null : $this->riadok($id, true);
            $vysledok = $zmena();
            $polozka = $id ?? (int) $vysledok;
            $popis = $this->riadok($polozka, false) ?? $pred;
            if ($popis === null) {
                throw new DomainException('Položka neexistuje.');
            }
            $this->db->prepare('INSERT INTO adm_historia (kedy, kto, entita, polozka_id, typ, kluc, nazov, akcia, pred, vratene_z)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                $this->cas(), $kto, self::ENTITA, $polozka, (string) $popis['typ'], (string) $popis['kluc'], self::nazov($popis),
                $akcia, $pred === null ? null : self::snimka($pred), $vrateneZ,
            ]);
            return $vysledok;
        });
    }

    /**
     * Záznamy histórie, najnovšie prvé. $polozka = id položky adm_obsah, $typ = novinka/pretek/album.
     * @return list<array{id:int, kedy:string, kto:string, polozka_id:int, typ:string, kluc:string, nazov:string, akcia:string,
     *   ma_pred:bool, stav_pred:string, vratene_z:?int, verzia:int, existuje:bool}>
     */
    public function zoznam(?int $polozka = null, string $typ = '', int $limit = 200): array
    {
        $kde = ['h.entita = ?'];
        $parametre = [self::ENTITA];
        if ($polozka !== null) {
            $kde[] = 'h.polozka_id = ?';
            $parametre[] = $polozka;
        }
        if ($typ !== '') {
            $kde[] = 'h.typ = ?';
            $parametre[] = $typ;
        }
        $q = $this->db->prepare("SELECT h.id, h.kedy, COALESCE(NULLIF(p.meno, ''), p.email, '') AS kto, h.polozka_id, h.typ, h.kluc,
                h.nazov, h.akcia, h.pred IS NOT NULL AS ma_pred, COALESCE(JSON_UNQUOTE(JSON_EXTRACT(h.pred, '$.stav')), '') AS stav_pred,
                h.vratene_z, o.verzia
            FROM adm_historia h LEFT JOIN adm_pouzivatelia p ON p.id = h.kto LEFT JOIN adm_obsah o ON o.id = h.polozka_id
            WHERE " . implode(' AND ', $kde) . ' ORDER BY h.id DESC LIMIT ' . max(1, min(1000, $limit)));
        $q->execute($parametre);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'kedy' => (string) $r['kedy'], 'kto' => (string) $r['kto'], 'polozka_id' => (int) $r['polozka_id'],
            'typ' => (string) $r['typ'], 'kluc' => (string) $r['kluc'], 'nazov' => (string) $r['nazov'], 'akcia' => (string) $r['akcia'],
            'ma_pred' => (bool) $r['ma_pred'], 'stav_pred' => (string) $r['stav_pred'],
            'vratene_z' => $r['vratene_z'] === null ? null : (int) $r['vratene_z'],
            'verzia' => $r['verzia'] === null ? 0 : (int) $r['verzia'], 'existuje' => $r['verzia'] !== null,
        ], $q->fetchAll());
    }

    /**
     * Jeden záznam so stavom pred zmenou (dekódovaný) a aktuálnym stavom položky.
     * @return array{id:int, kedy:string, polozka_id:int, typ:string, kluc:string, nazov:string, akcia:string,
     *   pred:array<string, mixed>|null, teraz:array<string, mixed>|null}|null
     */
    public function najdi(int $hid): ?array
    {
        $q = $this->db->prepare('SELECT id, kedy, polozka_id, typ, kluc, nazov, akcia, pred FROM adm_historia WHERE id = ? AND entita = ?');
        $q->execute([$hid, self::ENTITA]);
        $r = $q->fetch();
        if ($r === false) {
            return null;
        }
        $pred = $r['pred'] === null ? null : json_decode((string) $r['pred'], true, 8, JSON_THROW_ON_ERROR);
        return [
            'id' => (int) $r['id'], 'kedy' => (string) $r['kedy'], 'polozka_id' => (int) $r['polozka_id'], 'typ' => (string) $r['typ'],
            'kluc' => (string) $r['kluc'], 'nazov' => (string) $r['nazov'], 'akcia' => (string) $r['akcia'],
            'pred' => is_array($pred) ? $pred : null, 'teraz' => $this->riadok((int) $r['polozka_id'], false),
        ];
    }

    /**
     * Obnoví stav pred zmenou $hid ako novú zmenu. $verzia = verzia položky, ktorú používateľ videl (0 = neexistovala).
     * Volať v transakcii zverejnenia, ak je položka (teraz alebo po vrátení) zverejnená.
     * @return array{id:int, stav_teraz:string, stav_po:string}
     */
    public function vrat(int $hid, int $verzia, int $kto): array
    {
        $z = $this->najdi($hid);
        if ($z === null) {
            throw new DomainException('Záznam histórie neexistuje.');
        }
        if ($z['pred'] === null) {
            throw new DomainException('Pred touto zmenou položka neexistovala, nie je čo vrátiť.');
        }
        if (!isset(self::TYPY[(string) ($z['pred']['typ'] ?? '')])) {
            throw new DomainException('Tento typ obsahu sa nedá vrátiť.');
        }
        $id = $z['polozka_id'];
        $pred = $z['pred'];
        $stavTeraz = '';
        $this->zmen($id, 'vratenie', $kto, function () use ($id, $pred, $verzia, $kto, &$stavTeraz): void {
            $teraz = $this->riadok($id, true);
            if (($teraz === null ? 0 : (int) $teraz['verzia']) !== $verzia) {
                throw new DomainException('Položku medzitým zmenil niekto iný. Obnovte stránku histórie a skúste to znova.');
            }
            $stavTeraz = $teraz === null ? '' : (string) $teraz['stav'];
            $this->overMedia($pred);
            $hodnoty = array_map(static fn (string $s): mixed => $pred[$s] ?? null, self::STLPCE);
            try {
                if ($teraz !== null) {
                    $nastav = implode(', ', array_map(static fn (string $s): string => "{$s} = ?", self::STLPCE));
                    $this->db->prepare("UPDATE adm_obsah SET {$nastav}, verzia = verzia + 1, upravil = ?, upravene = ? WHERE id = ? AND verzia = ?")
                        ->execute([...$hodnoty, $kto, $this->cas(), $id, $verzia]);
                } else {
                    $stlpce = implode(', ', self::STLPCE);
                    $otazniky = implode(', ', array_fill(0, count(self::STLPCE), '?'));
                    $this->db->prepare("INSERT INTO adm_obsah (id, {$stlpce}, verzia, upravil, upravene) VALUES (?, {$otazniky}, ?, ?, ?)")
                        ->execute([$id, ...$hodnoty, (int) ($pred['verzia'] ?? 0) + 1, $kto, $this->cas()]);
                }
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    throw new DomainException('Iná položka už má adresu „' . (string) ($pred['kluc'] ?? '') . '“, vrátenie nie je možné.');
                }
                throw $e;
            }
        }, $hid);
        return ['id' => $id, 'stav_teraz' => $stavTeraz, 'stav_po' => (string) ($pred['stav'] ?? '')];
    }

    /** Stav položky pred zmenou $hid ('koncept'/'zverejnene') a jej aktuálny stav ('' = neexistuje). @return array{0:string, 1:string}|null */
    public function stavy(int $hid): ?array
    {
        $z = $this->najdi($hid);
        if ($z === null) {
            return null;
        }
        return [(string) ($z['pred']['stav'] ?? ''), (string) ($z['teraz']['stav'] ?? '')];
    }

    /** Zmaže záznamy staršie ako $dni dní. Vráti počet zmazaných. */
    public function vycisti(int $dni): int
    {
        $hranica = ($this->teraz)()->modify('-' . max(1, $dni) . ' days')->format('Y-m-d H:i:s');
        $q = $this->db->prepare('DELETE FROM adm_historia WHERE kedy < ?');
        $q->execute([$hranica]);
        return $q->rowCount();
    }

    /**
     * Spustí $f v transakcii; ak už transakcia beží (zverejnenie), použije ju.
     * @template T
     * @param Closure(): T $f
     * @return T
     */
    public static function transakcia(PDO $db, Closure $f): mixed
    {
        if ($db->inTransaction()) {
            return $f();
        }
        $db->beginTransaction();
        try {
            $v = $f();
            $db->commit();
            return $v;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** Obnovený obsah nesmie odkazovať na fotky/súbory, ktoré už v knižnici nie sú (na webe by chýbali). */
    private function overMedia(array $pred): void
    {
        $text = implode("\n", array_map(static fn (string $s): string => (string) ($pred[$s] ?? ''), ['data', 'data_en', 'koncept', 'koncept_en']));
        if (!preg_match_all('~media\\\\?/(?:subory\\\\?/)?([a-z0-9-]{1,100}\.(?:jpg|png|webp|pdf|gpx))~', $text, $m)) {
            return;
        }
        $existuju = [];
        foreach ($this->db->query('SELECT varianty FROM adm_media')->fetchAll(PDO::FETCH_COLUMN) as $json) {
            foreach ((array) json_decode((string) $json, true) as $v) {
                if (is_array($v) && isset($v[2])) {
                    $existuju[(string) $v[2]] = true;
                }
            }
        }
        $chybaju = array_values(array_unique(array_filter($m[1], static fn (string $s): bool => !isset($existuju[$s]))));
        if ($chybaju !== []) {
            throw new DomainException('Pôvodný stav používa fotky alebo súbory, ktoré sa medzitým zmazali (' . implode(', ', array_slice($chybaju, 0, 3))
                . '). Vrátenie by ich na webe nezobrazilo, preto sa neurobilo.');
        }
    }

    /** @return array<string, mixed>|null */
    private function riadok(int $id, bool $zamknut): ?array
    {
        $q = $this->db->prepare('SELECT id, ' . implode(', ', self::STLPCE) . ', verzia FROM adm_obsah WHERE id = ?' . ($zamknut ? ' FOR UPDATE' : ''));
        $q->execute([$id]);
        $r = $q->fetch();
        return $r === false ? null : $r;
    }

    /** @param array<string, mixed> $r */
    private static function snimka(array $r): string
    {
        $s = [];
        foreach ([...self::STLPCE, 'verzia'] as $k) {
            $s[$k] = $r[$k];
        }
        return json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Názov pre zoznam histórie: nazov z pracovnej verzie, inak kľúč. @param array<string, mixed> $r */
    private static function nazov(array $r): string
    {
        $d = json_decode((string) ($r['koncept'] ?? $r['data'] ?? ''), true);
        $n = is_array($d) && is_string($d['nazov'] ?? null) && $d['nazov'] !== '' ? $d['nazov'] : (string) $r['kluc'];
        return mb_substr($n, 0, 190);
    }

    private function cas(): string
    {
        return ($this->teraz)()->format('Y-m-d H:i:s');
    }
}

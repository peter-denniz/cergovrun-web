<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Closure;
use DomainException;
use PDO;

require_once __DIR__ . '/../../vyzvy/admin.php';

/**
 * Výzvy v administrácii (krok 8): rebríček (skryť, zobraziť, zmazať) a názov + text výzvy. Tenká vrstva nad funkciami
 * modulu Výziev (`app/vyzvy/admin.php`, menný priestor Vyzvy): tie robia len DB nad `vyz_*`, tu pribúda zápis do `adm_historia`
 * v tej istej transakcii ako zmena (rovnako ako Obsah\Nastavenia).
 *
 * História:
 *  - entita `vyz_zaznam` (rebríček): `polozka_id` = id záznamu, `typ` = obdobie, `kluc` = obdobie_od, `nazov` = id a obdobie,
 *    `pred` = {"skryte": bool} pri skrytí a zobrazení a NULL pri zmazaní. Meno ani čísla sa do histórie nikdy nezapisujú (GDPR).
 *    Vrátenie skrytia = tlačidlo Zobraziť; zmazanie sa nevracia (v histórii nie sú údaje, z ktorých by sa dal záznam obnoviť).
 *  - entita `vyz_vyzva` (názov a text výzvy): `pred` = {nazov, text, aktivna} pred zmenou; Vrátiť je priamo na obrazovke Výzvy.
 * Obrazovka História (krok 9) filtruje entitu `obsah`, tieto záznamy tam nie sú (čistenie po 365 dňoch ich zahŕňa).
 */
final class VyzvaSprava
{
    public const ENTITA_ZAZNAM = 'vyz_zaznam';
    public const ENTITA_VYZVA = 'vyz_vyzva';
    public const MAX_NAZOV = \Vyzvy\MAX_NAZOV;
    /** Najviac znakov vyčisteného HTML textu výzvy. */
    public const MAX_TEXT = 20000;

    /** @param Closure(): \DateTimeImmutable $teraz */
    public function __construct(private readonly PDO $db, private readonly Closure $teraz)
    {
    }

    /**
     * Rebríček vrátane skrytých.
     * @return list<array{id:int, meno:string, km:float, vyskove_m:int, obdobie:string, obdobie_od:string, upravene:string, skryte:bool}>
     */
    public function rebricek(string $obdobie, ?string $den): array
    {
        return \Vyzvy\rebricek($this->db, $obdobie, $den, true);
    }

    /** @return array{nazov:string, text:string, aktivna:bool, upravene:?string} */
    public function citaj(): array
    {
        return \Vyzvy\vyzvaCitaj($this->db);
    }

    /**
     * Skryje alebo zobrazí záznam rebríčka. @return bool false = už bol v tomto stave (nič sa nezmenilo)
     * @throws DomainException záznam neexistuje
     */
    public function skry(int $id, bool $skryt, ?int $kto): bool
    {
        return (bool) Historia::transakcia($this->db, function () use ($id, $skryt, $kto): bool {
            $pred = \Vyzvy\skrytZaznam($this->db, $id, $skryt);
            if ($pred === null) {
                throw new DomainException('Záznam už neexistuje.');
            }
            if ($pred['skryte'] === $skryt) {
                return false;
            }
            $this->historia(self::ENTITA_ZAZNAM, $id, $pred['obdobie'], $pred['obdobie_od'], self::nazovZaznamu($pred),
                $skryt ? 'skrytie' : 'zobrazenie', self::json(['skryte' => $pred['skryte']]), $kto);
            return true;
        });
    }

    /** Natrvalo zmaže záznam; do histórie ide len id a obdobie. @throws DomainException záznam neexistuje */
    public function zmaz(int $id, ?int $kto): void
    {
        Historia::transakcia($this->db, function () use ($id, $kto): void {
            $pred = \Vyzvy\zmazatZaznam($this->db, $id);
            if ($pred === null) {
                throw new DomainException('Záznam už neexistuje.');
            }
            $this->historia(self::ENTITA_ZAZNAM, $id, $pred['obdobie'], $pred['obdobie_od'], self::nazovZaznamu($pred), 'zmazanie', null, $kto);
        });
    }

    /**
     * Uloží názov, text a „aktívna“ (text sa tu ešte raz vyčistí). Volať v closure Zverejnenie::zverejni, ak sa má web vygenerovať.
     * @return bool false = bez zmeny (nič sa nezapísalo)
     */
    public function uloz(string $nazov, string $textHtml, bool $aktivna, ?int $kto, string $akcia = 'uprava', ?int $vrateneZ = null): bool
    {
        [$nazov, $textHtml, $chyby] = self::over($nazov, $textHtml);
        if ($chyby !== []) {
            throw new DomainException($chyby[0]);
        }
        return (bool) Historia::transakcia($this->db, function () use ($nazov, $textHtml, $aktivna, $kto, $akcia, $vrateneZ): bool {
            $pred = \Vyzvy\vyzvaCitaj($this->db);
            if ($pred['nazov'] === $nazov && $pred['text'] === $textHtml && $pred['aktivna'] === $aktivna) {
                return false;
            }
            // stav pred zmenou vráti sama funkcia (číta ho pod zámkom), do histórie ide ten
            $pred = \Vyzvy\vyzvaUloz($this->db, $nazov, $textHtml, $aktivna, $kto ?? 0);
            $this->historia(self::ENTITA_VYZVA, 1, 'vyzva', 'vyzva', 'Výzva: ' . $nazov, $akcia,
                self::json(['nazov' => $pred['nazov'], 'text' => $pred['text'], 'aktivna' => $pred['aktivna']]), $kto, $vrateneZ);
            return true;
        });
    }

    /**
     * Obnoví názov, text a „aktívna“ pred zmenou $hid ako novú zmenu. Volať v closure Zverejnenie::zverejni.
     * @return bool false = výzva je už v tomto stave
     * @throws DomainException záznam histórie neexistuje alebo sa nedá vrátiť
     */
    public function vrat(int $hid, ?int $kto): bool
    {
        $q = $this->db->prepare('SELECT pred FROM adm_historia WHERE id = ? AND entita = ?');
        $q->execute([$hid, self::ENTITA_VYZVA]);
        $pred = $q->fetchColumn();
        if ($pred === false) {
            throw new DomainException('Záznam histórie neexistuje.');
        }
        $p = json_decode((string) $pred, true);
        if (!is_array($p) || !is_string($p['nazov'] ?? null) || !is_string($p['text'] ?? null) || !is_bool($p['aktivna'] ?? null)) {
            throw new DomainException('Tento záznam sa nedá vrátiť.');
        }
        return $this->uloz($p['nazov'], $p['text'], $p['aktivna'], $kto, 'vratenie', $hid);
    }

    /**
     * Posledné zmeny názvu a textu výzvy (najnovšie prvé).
     * @return list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}>
     */
    public function historiaVyzvy(int $limit = 8): array
    {
        return $this->zoznamHistorie(self::ENTITA_VYZVA, $limit);
    }

    /**
     * Posledné zásahy do rebríčka (bez mien).
     * @return list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}>
     */
    public function historiaZaznamov(int $limit = 15): array
    {
        return $this->zoznamHistorie(self::ENTITA_ZAZNAM, $limit);
    }

    /** Názov a text aktívnej výzvy pre export do `vyzva.json`; prázdne pole, ak výzva nie je aktívna. @return array{nazov?:string, text?:string} */
    public static function pre(PDO $db): array
    {
        $v = \Vyzvy\vyzvaCitaj($db);
        return $v['aktivna'] ? ['nazov' => $v['nazov'], 'text' => $v['text']] : [];
    }

    /**
     * Overenie a vyčistenie vstupu z formulára: názov bez riadiacich znakov (najviac 80 znakov), text cez CistenieHtml::cisti.
     * @return array{0: string, 1: string, 2: list<string>} [názov, vyčistený text, chyby]
     */
    public static function over(string $nazov, string $text): array
    {
        $chyby = [];
        if (!mb_check_encoding($nazov, 'UTF-8') || !mb_check_encoding($text, 'UTF-8')) {
            return ['', '', ['Text musí byť v UTF-8.']];
        }
        $nazov = trim($nazov);
        if (preg_match('/[\x00-\x1f\x7f]/u', $nazov) === 1) {
            $chyby[] = 'Názov musí byť na jeden riadok bez riadiacich znakov.';
            $nazov = '';
        }
        if (mb_strlen($nazov) > self::MAX_NAZOV) {
            $chyby[] = 'Názov môže mať najviac ' . self::MAX_NAZOV . ' znakov.';
        }
        $text = CistenieHtml::cisti(str_replace(["\r\n", "\r"], "\n", $text), CistenieHtml::ZNACKY, false);
        if (mb_strlen($text) > self::MAX_TEXT) {
            $chyby[] = 'Text je príliš dlhý (najviac ' . self::MAX_TEXT . ' znakov).';
        }
        return [$nazov, $text, $chyby];
    }

    // ---------- DB ----------

    /** @param array{id:int, obdobie:string, obdobie_od:string} $z */
    private static function nazovZaznamu(array $z): string
    {
        return 'Záznam #' . $z['id'] . ' (' . $z['obdobie'] . ' od ' . $z['obdobie_od'] . ')';
    }

    private static function json(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function historia(string $entita, int $polozka, string $typ, string $kluc, string $nazov, string $akcia, ?string $pred, ?int $kto,
        ?int $vrateneZ = null): void
    {
        $this->db->prepare('INSERT INTO adm_historia (kedy, kto, entita, polozka_id, typ, kluc, nazov, akcia, pred, vratene_z)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([($this->teraz)()->format('Y-m-d H:i:s'), $kto, $entita, $polozka, $typ, $kluc,
            mb_substr($nazov, 0, 190), $akcia, $pred, $vrateneZ]);
    }

    /** @return list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}> */
    private function zoznamHistorie(string $entita, int $limit): array
    {
        $q = $this->db->prepare("SELECT h.id, h.kedy, COALESCE(NULLIF(p.meno, ''), p.email, '') AS kto, h.akcia, h.nazov
            FROM adm_historia h LEFT JOIN adm_pouzivatelia p ON p.id = h.kto
            WHERE h.entita = ? ORDER BY h.id DESC LIMIT " . max(1, min(100, $limit)));
        $q->execute([$entita]);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'kedy' => (string) $r['kedy'],
            'kto' => (string) $r['kto'], 'akcia' => (string) $r['akcia'], 'nazov' => (string) $r['nazov']], $q->fetchAll());
    }
}

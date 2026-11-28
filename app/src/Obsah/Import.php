<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Import data/*.json do adm_obsah (a `_popis` trás do adm_nastavenia). Všetko v jednej transakcii:
 * pri chybe v ktoromkoľvek súbore sa nezapíše nič. Importované položky majú stav `zverejnene`.
 * Ak typ už má riadky, import sa odmietne (neprepíše redaktorovu prácu), kým sa nezadá $prepis;
 * potom sa riadky daného typu najprv zmažú (koncepty aj úpravy sa stratia).
 */
final class Import
{
    public function __construct(private readonly PDO $db, private readonly ?DateTimeImmutable $teraz = null)
    {
    }

    /**
     * @return array<string, int> počet importovaných položiek podľa názvu súboru
     */
    public function spusti(string $priecinok, bool $prepis = false): array
    {
        $nacitane = [];
        foreach (Typy::SUBORY as $subor => $def) {
            $cesta = rtrim($priecinok, '\\/') . DIRECTORY_SEPARATOR . $subor;
            if (!is_file($cesta)) {
                throw new RuntimeException("Chýba súbor {$cesta}");
            }
            try {
                $obsah = Formatovac::nacitaj((string) file_get_contents($cesta));
            } catch (JsonException $e) {
                throw new RuntimeException("{$subor}: neplatný JSON ({$e->getMessage()})", 0, $e);
            }
            $nacitane[$subor] = $this->riadky($subor, $def, $obsah);
        }

        $cas = ($this->teraz ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $vysledok = [];
        $this->db->beginTransaction();
        try {
            foreach ($nacitane as $subor => ['riadky' => $riadky, 'popis' => $popis]) {
                $typ = Typy::SUBORY[$subor]['typ'];
                $existuje = (int) $this->db->query("SELECT COUNT(*) FROM adm_obsah WHERE typ = " . $this->db->quote($typ))->fetchColumn();
                if ($existuje > 0 && !$prepis) {
                    throw new RuntimeException("V DB už je obsah typu '{$typ}' ({$existuje} položiek); použi --prepis");
                }
                if ($existuje > 0) {
                    $this->db->prepare('DELETE FROM adm_obsah WHERE typ = ?')->execute([$typ]);
                }
                $vloz = $this->db->prepare(
                    'INSERT INTO adm_obsah (typ, web, kluc, stav, poradie, datum, ukazka, data, upravene, zverejnene) '
                    . "VALUES (?, ?, ?, 'zverejnene', ?, ?, ?, ?, ?, ?)"
                );
                foreach ($riadky as $poradie => $r) {
                    $vloz->execute([$typ, $r['web'], $r['kluc'], $poradie, $r['datum'], $r['ukazka'], $r['data'], $cas, $cas]);
                }
                if ($typ === 'trat') {
                    $this->nastavenie(Typy::NASTAVENIE_TRATE_POPIS, $popis, $cas);
                }
                $vysledok[$subor] = count($riadky);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $vysledok;
    }

    private function nastavenie(string $kluc, ?string $hodnota, string $cas): void
    {
        if ($hodnota === null) {
            $this->db->prepare('DELETE FROM adm_nastavenia WHERE kluc = ?')->execute([$kluc]);
            return;
        }
        $this->db->prepare(
            'INSERT INTO adm_nastavenia (kluc, hodnota, upravene) VALUES (?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE hodnota = VALUES(hodnota), upravene = VALUES(upravene)'
        )->execute([$kluc, Formatovac::kompaktne($hodnota), $cas]);
    }

    /**
     * @param array{typ:string, tvar:string, kluc:string} $def
     * @return array{riadky: list<array{web:string, kluc:string, datum:string, ukazka:int, data:string}>, popis: ?string}
     */
    private function riadky(string $subor, array $def, mixed $obsah): array
    {
        if (!is_array($obsah)) {
            throw new RuntimeException("{$subor}: čakal sa objekt alebo pole");
        }
        $riadky = [];
        $popis = null;
        if ($def['tvar'] === 'jeden') {
            if ($obsah === [] || array_is_list($obsah)) {
                throw new RuntimeException("{$subor}: čakal sa jeden objekt");
            }
            $riadky[] = $this->riadok($def['typ'], $def['kluc'], $obsah);
        } elseif ($def['tvar'] === 'mapa') {
            if (array_is_list($obsah)) {
                throw new RuntimeException("{$subor}: čakal sa objekt trasa => body");
            }
            foreach ($obsah as $kluc => $hodnota) {
                $kluc = (string) $kluc;
                if ($kluc === '_popis' && is_string($hodnota)) {
                    $popis = $hodnota;
                } elseif (str_starts_with($kluc, '_') || !is_array($hodnota) || !array_is_list($hodnota)) {
                    throw new RuntimeException("{$subor}: nepodporovaný kľúč '{$kluc}'");
                } else {
                    $riadky[] = $this->riadok($def['typ'], $kluc, $hodnota);
                }
            }
            if (array_key_first($obsah) !== '_popis' && $popis !== null) {
                throw new RuntimeException("{$subor}: `_popis` musí byť prvý kľúč (inak by export zmenil poradie)");
            }
        } else {
            if (!array_is_list($obsah)) {
                throw new RuntimeException("{$subor}: čakalo sa pole objektov");
            }
            $videne = [];
            foreach ($obsah as $i => $polozka) {
                $kluc = is_array($polozka) ? ($polozka[$def['kluc']] ?? null) : null;
                if (!is_string($kluc) || $kluc === '') {
                    throw new RuntimeException("{$subor}: položka {$i} nemá `{$def['kluc']}`");
                }
                if (isset($videne[mb_strtolower($kluc)])) {
                    throw new RuntimeException("{$subor}: opakovaný kľúč '{$kluc}'");
                }
                $videne[mb_strtolower($kluc)] = true;
                $riadky[] = $this->riadok($def['typ'], $kluc, $polozka);
            }
        }
        return ['riadky' => $riadky, 'popis' => $popis];
    }

    /** @return array{web:string, kluc:string, datum:string, ukazka:int, data:string} */
    private function riadok(string $typ, string $kluc, array $polozka): array
    {
        $datum = $polozka['datum'] ?? $polozka['zaciatok'] ?? '';
        return [
            'web' => in_array($typ, ['pretek', 'trat'], true) ? $kluc : 'klub',
            'kluc' => $kluc,
            'datum' => is_string($datum) ? mb_substr($datum, 0, 16) : '',
            'ukazka' => !empty($polozka['ukazka']) ? 1 : 0,
            'data' => Formatovac::kompaktne($polozka),
        ];
    }
}

<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use DateTimeImmutable;

/**
 * Článok Noviniek: polia z formulára → objekt v tvare data/novinky.json a späť.
 *
 * Pravidlá (krok 5):
 * - Poradie kľúčov nového článku je ako v novinky.json; pri úprave sa vychádza z uloženého objektu
 *   (poradie a neznáme kľúče ostanú), prepíšu sa len známe polia.
 * - novinky.js vkladá nazov, perex, kategoria, obrazok a obrazok_popis do stránky ako HTML bez escapovania
 *   (uvod.js ich escapuje). Preto sa v týchto poliach odmietnu znaky < > a entity (&amp; …); samotné & je v poriadku.
 *   Do atribútu (alt) ide len obrazok_popis, preto len v ňom sa odmietne aj ".
 * - obrazok je prázdny alebo súbor z galeria/ (zoznam dá volajúci), obsah prechádza cez CistenieHtml.
 * - slug sa vytvorí z nadpisu (ASCII) a po vytvorení článku sa nemení (adresa novinky/#slug).
 */
final class Clanok
{
    public const KLUCE = ['slug', 'nazov', 'datum', 'kategoria', 'obrazok', 'obrazok_popis', 'perex', 'obsah', 'ukazka'];

    public const KATEGORIE = ['Preteky', 'Klub'];

    public const MAX = ['nazov' => 160, 'kategoria' => 40, 'obrazok_popis' => 200, 'perex' => 600, 'obsah' => 100000];

    /**
     * Overí formulár a vráti [data, chyby]. Pri chybách je data null.
     * @param array<string, mixed> $form polia z POST
     * @param array<string, mixed>|null $povodne uložený objekt (pri úprave), null = nový článok
     * @param list<string> $obrazky povolené cesty obrázkov (galeria/…)
     * @return array{0: array<string, mixed>|null, 1: array<string, string>}
     */
    public static function zFormulara(array $form, ?array $povodne, array $obrazky): array
    {
        $text = static fn (string $k): string => is_string($form[$k] ?? null) ? self::normalizuj($form[$k]) : '';
        $chyby = [];

        $nazov = trim($text('nazov'));
        if ($nazov === '') {
            $chyby['nazov'] = 'Nadpis je povinný.';
        }
        $perex = trim($text('perex'));
        $kategoria = trim($text('kategoria'));
        if ($kategoria === '') {
            $chyby['kategoria'] = 'Vyberte kategóriu.';
        }
        $popis = trim($text('obrazok_popis'));
        foreach (['nazov' => $nazov, 'perex' => $perex, 'kategoria' => $kategoria, 'obrazok_popis' => $popis] as $k => $v) {
            if (mb_strlen($v) > self::MAX[$k]) {
                $chyby[$k] = 'Text je príliš dlhý (najviac ' . self::MAX[$k] . ' znakov).';
            } elseif (preg_match('/[<>]|&(#?[a-z0-9]+);/i', $v)) {
                $chyby[$k] = 'Text nesmie obsahovať znaky < > ani HTML entity.';
            } elseif ($k === 'obrazok_popis' && str_contains($v, '"')) {
                $chyby[$k] = 'Popis fotky nesmie obsahovať úvodzovky " (použite „ “).';
            }
        }

        $datum = trim($text('datum'));
        if ($datum !== '') {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
            if ($d === false || $d->format('Y-m-d') !== $datum) {
                $chyby['datum'] = 'Dátum musí byť v tvare RRRR-MM-DD.';
            }
        }

        $obrazok = trim($text('obrazok'));
        if ($obrazok !== '' && !in_array($obrazok, $obrazky, true)) {
            $chyby['obrazok'] = 'Vyberte fotku zo zoznamu.';
        }
        if ($obrazok !== '' && $popis === '' && !isset($chyby['obrazok_popis'])) {
            $chyby['obrazok_popis'] = 'Fotka potrebuje popis (pre nevidiacich a vyhľadávače).';
        }

        $obsahVstup = $text('obsah');
        if (strlen($obsahVstup) > self::MAX['obsah']) {
            $chyby['obsah'] = 'Text článku je príliš dlhý.';
        }
        $obsah = CistenieHtml::cisti($obsahVstup, CistenieHtml::ZNACKY, false);

        if ($povodne !== null) {
            $slug = is_string($povodne['slug'] ?? null) ? $povodne['slug'] : '';
        } else {
            $slug = trim($text('slug'));
            $slug = $slug === '' ? self::slug($nazov) : $slug;
            if (!self::jePlatnySlug($slug)) {
                $chyby['slug'] = 'Adresa smie mať len malé písmená bez diakritiky, číslice a pomlčky (najviac 120 znakov).';
            }
        }

        if ($chyby !== []) {
            return [null, $chyby];
        }
        $nove = [
            'slug' => $slug,
            'nazov' => $nazov,
            'datum' => $datum,
            'kategoria' => $kategoria,
            'obrazok' => $obrazok,
            'obrazok_popis' => $obrazok === '' ? '' : $popis,
            'perex' => $perex,
            'obsah' => $obsah,
            'ukazka' => ($form['ukazka'] ?? '') === '1',
        ];
        if ($povodne === null) {
            return [$nove, []];
        }
        $data = $povodne;
        foreach ($nove as $k => $v) {
            $data[$k] = $v;
        }
        return [$data, []];
    }

    /** Hodnoty pre formulár z uloženého objektu. @return array<string, string> */
    public static function doFormulara(array $data): array
    {
        $von = [];
        foreach (self::KLUCE as $k) {
            $v = $data[$k] ?? '';
            $von[$k] = $k === 'ukazka' ? (!empty($v) ? '1' : '') : (is_scalar($v) ? (string) $v : '');
        }
        return $von;
    }

    public static function jePlatnySlug(string $slug): bool
    {
        return strlen($slug) <= 120 && preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $slug) === 1;
    }

    /** ASCII adresa z nadpisu: „Beh hrebeňom 2026!“ → beh-hrebenom-2026. */
    public static function slug(string $nazov): string
    {
        $mapa = ['á' => 'a', 'ä' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ĺ' => 'l', 'ľ' => 'l',
            'ň' => 'n', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ŕ' => 'r', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u',
            'ů' => 'u', 'ü' => 'u', 'ý' => 'y', 'ž' => 'z'];
        $s = strtr(mb_strtolower($nazov, 'UTF-8'), $mapa);
        $s = (string) preg_replace('/[^a-z0-9]+/', '-', $s);
        $s = trim($s, '-');
        if (strlen($s) > 80) {
            $s = rtrim(substr($s, 0, 80), '-');
        }
        return $s;
    }

    /** Konce riadkov na \n, odstránenie riadiacich znakov okrem \n a \t; neplatné UTF-8 = prázdny text. */
    private static function normalizuj(string $v): string
    {
        if (!mb_check_encoding($v, 'UTF-8')) {
            return '';
        }
        $v = str_replace(["\r\n", "\r"], "\n", $v);
        return (string) preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $v);
    }
}

<?php
declare(strict_types=1);

namespace Cergovrun\Generator;

/**
 * Texty stránok z administrácie (Stránky): definícia polí `stranky/polia.json` a prepisy `texty.json` v dátach
 * ({web: {vystup: {pole: hodnota}}}). Rovnaké pravidlá ako texty_sablony, hodnota_pola a prepisy_stranky v zostav.py:
 * prázdny alebo chýbajúci prepis = predvolený text, takže bez úprav je výstup bajtovo rovnaký.
 *
 * Polia: `kam` = meta (titul, popis, obrazok každej stránky), sablona (značka {{t <id>}} v šablóne stránky) alebo klub
 * (cesta v data/klub.json; zapíše ich až Export, generátor ich nevidí).
 */
final class Texty
{
    /**
     * Prepisy jednej stránky; chýbajúce alebo neplatné = [].
     * @param array<string, mixed> $texty
     * @return array<string, mixed>
     */
    public static function prepis(array $texty, string $web, string $vystup): array
    {
        $w = $texty[$web] ?? null;
        $p = is_array($w) ? ($w[$vystup] ?? null) : null;
        return is_array($p) ? $p : [];
    }

    /** @param array<string, mixed> $prepis */
    public static function hodnota(array $prepis, string $pole, string $predvolene): string
    {
        $v = $prepis[$pole] ?? null;
        return is_string($v) && $v !== '' ? $v : $predvolene;
    }

    /** Text pola do HTML: typ html sa vkladá ako je (čistí ho administrácia pri ukladaní), ostatné sa escapujú, pevná medzera ide ako &nbsp;. */
    public static function vykresli(string $typ, string $hodnota): string
    {
        return $typ === 'html' ? $hodnota : strtr(Py::escape($hodnota), ["\u{A0}" => '&nbsp;']);
    }

    /**
     * Text z editora (HTML vyčistené administráciou): súbor z knižnice médií `media/subory/…` ide na adresu webu klubu
     * (médiá sú len tam) a kotva `#id` na adresu stránky (stránka v podpriečinku má <base>, ktorá by kotvu poslala na koreň
     * webu). Prepis odkazy_v_texte v zostav.py.
     */
    public static function odkazy(string $text, string $klub, string $strana): string
    {
        return strtr($text, ['<a href="media/subory/' => '<a href="' . Py::escape($klub) . 'media/subory/',
            '<a href="#' => '<a href="' . Py::escape($strana) . '#']);
    }

    /**
     * Hodnoty značiek {{t pole}} šablóny stránky.
     * @param array<string, mixed> $polia obsah polia.json
     * @param array<string, mixed> $prepis
     * @return array<string, string>
     */
    public static function sablona(array $polia, string $sablona, array $prepis, string $klub = '', string $strana = ''): array
    {
        $von = [];
        foreach ($polia['sablony'][$sablona]['polia'] ?? [] as $p) {
            $hodnota = self::vykresli((string) $p['typ'], self::hodnota($prepis, (string) $p['id'], (string) $p['predvolene']));
            $von['t ' . $p['id']] = $p['typ'] === 'html' && $klub !== '' ? self::odkazy($hodnota, $klub, $strana) : $hodnota;
        }
        return $von;
    }

    /**
     * Stránky, ktoré sa dajú upraviť: stránky webov zo stranky.json (aj anglická), ktoré majú záznam v polia.json `stranky`.
     * Kľúč = "web/vystup". Polia: meta + polia šablóny + polia z data/klub.json (len O klube).
     * @param array<string, mixed> $stranky obsah stranky.json
     * @param array<string, mixed> $polia obsah polia.json
     * @return array<string, array{web:string, vystup:string, nazov:string, poznamka:string, polia:list<array<string, mixed>>}>
     */
    public static function stranky(array $stranky, array $polia): array
    {
        $von = [];
        foreach ($stranky as $web => $conf) {
            if (str_starts_with((string) $web, '_') || !is_array($conf)) {
                continue;
            }
            $zoznam = $conf['stranky'] ?? [];
            if (isset($conf['en']) && is_array($conf['en'])) {
                $zoznam[] = $conf['en'];
            }
            foreach ($zoznam as $s) {
                $vystup = (string) ($s['vystup'] ?? '');
                $kluc = $web . '/' . $vystup;
                $def = $polia['stranky'][$kluc] ?? null;
                if (!is_array($def)) {
                    continue;
                }
                $pole = [];
                foreach ($polia['meta'] ?? [] as $m) {
                    $m['kam'] = 'meta';
                    $m['predvolene'] = (string) ($s[$m['id']] ?? '');
                    $pole[] = $m;
                }
                foreach ($polia['sablony'][$s['sablona'] ?? '']['polia'] ?? [] as $m) {
                    $m['kam'] = 'sablona';
                    $pole[] = $m;
                }
                foreach ($def['klub'] ?? [] as $m) {
                    $m['kam'] = 'klub';
                    $pole[] = $m;
                }
                $von[$kluc] = ['web' => (string) $web, 'vystup' => $vystup, 'nazov' => (string) ($def['nazov'] ?? $kluc),
                    'poznamka' => (string) ($def['poznamka'] ?? ''), 'polia' => $pole];
            }
        }
        return $von;
    }
}

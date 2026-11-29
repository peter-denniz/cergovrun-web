<?php
declare(strict_types=1);

namespace Cergovrun\Generator;

use Cergovrun\Obsah\Typy;
use RuntimeException;

/**
 * Vlastné stránky z blokov (úprava 8, Stránky › Nová stránka): `data/vlastne-stranky.json` = zoznam
 * {id, web, slug, nazov, uvod, bloky: [{nadpis, text, obrazok, alt, odkaz_text, odkaz, subor, subor_text}]}.
 * Prepis funkcií vlastne_stranky, vlastna_stranka, bloky_vlastnej a hodnoty_vlastnej zo zostav.py (výstup bajtovo rovnaký).
 * Stránka je na svojom webe v <slug>/index.html zo šablóny `_vlastna` v stranky.json. Text bloku je HTML, ktoré vyčistila
 * administrácia (Obsah\CistenieHtml), vkladá sa ako je; ostatné polia sa escapujú. Obsah ide do šablóny ako hodnoty
 * značiek, takže `{{…}}` v texte sa nevykladá.
 */
final class VlastnaStranka
{
    public const SABLONA = '_vlastna';
    public const POLIA_BLOKU = ['nadpis', 'text', 'obrazok', 'alt', 'odkaz_text', 'odkaz', 'subor', 'subor_text'];

    /**
     * Vlastné stránky podľa webu ([] ak súbor nie je). Neznámy web, neplatný alebo obsadený slug = chyba.
     * @param array<string, mixed> $stranky
     * @return array<string, list<array<string, mixed>>>
     */
    public static function zDat(string $zdrojDat, array $stranky): array
    {
        $cesta = $zdrojDat . '/' . Typy::VLASTNE;
        if (!isset($stranky[self::SABLONA]) || !is_file($cesta)) {
            return [];
        }
        $data = Py::citajJson($cesta);
        $von = [];
        foreach (is_array($data) && array_is_list($data) ? $data : [] as $v) {
            $web = is_array($v) ? ($v['web'] ?? null) : null;
            $slug = is_array($v) ? ($v['slug'] ?? null) : null;
            if (!is_string($web) || str_starts_with($web, '_') || !is_array($stranky[$web] ?? null)) {
                throw new RuntimeException('vlastná stránka na neznámom webe: ' . (is_scalar($web) ? (string) $web : gettype($web)));
            }
            $obsadene = self::obsadene($stranky[$web]);
            $opakovany = false;
            foreach ($von[$web] ?? [] as $x) {
                $opakovany = $opakovany || $x['slug'] === $slug;
            }
            if (!NovyPretek::jeSlug($slug) || in_array($slug, $obsadene, true) || $opakovany) {
                throw new RuntimeException('neplatná alebo obsadená adresa vlastnej stránky: ' . $web . '/' . (is_scalar($slug) ? (string) $slug : gettype($slug)));
            }
            $von[$web][] = $v;
        }
        return $von;
    }

    /**
     * Prvé časti výstupov a obsahových priečinkov webu (novinky, galeria, 404, en…): tie vlastná stránka mať nemôže.
     * @param array<string, mixed> $conf
     * @return list<string>
     */
    public static function obsadene(array $conf): array
    {
        $von = [];
        foreach ($conf['stranky'] ?? [] as $s) {
            $von[] = (string) preg_replace('/\.html$/D', '', explode('/', (string) ($s['vystup'] ?? ''))[0]);
        }
        foreach ($conf['subory'] ?? [] as $p) {
            $von[] = explode('/', (string) $p)[0];
        }
        if (isset($conf['en']['vystup'])) {
            $von[] = explode('/', (string) $conf['en']['vystup'])[0];
        }
        return $von;
    }

    /**
     * Záznam stránky (ako v stranky.json) zo šablóny `_vlastna`; kľúč `vlastna` nesie dáta pre hodnoty().
     * @param array<string, mixed> $stranky
     * @param array<string, mixed> $v
     * @return array<string, mixed>
     */
    public static function stranka(array $stranky, array $v): array
    {
        $nazov = self::text($v, 'nazov') !== '' ? self::text($v, 'nazov') : (string) $v['slug'];
        $s = $stranky[self::SABLONA];
        unset($s['_popis']);
        $s = $s + ['vystup' => $v['slug'] . '/index.html', 'titul' => $nazov . ' · Čergovrun',
            'popis' => self::text($v, 'uvod') !== '' ? self::text($v, 'uvod') : $nazov, 'vlastna' => $v];
        foreach (self::bloky($v) as $b) {
            if ($b['obrazok'] !== '') {
                $s['obrazok'] = 'klub ' . $b['obrazok']; // knižnica médií a galéria sú na webe klubu
                break;
            }
        }
        return $s;
    }

    /**
     * Bloky s textovými poľami (iné hodnoty = prázdny text); blok bez nadpisu, textu, obrázka, odkazu aj súboru vypadne.
     * @param array<string, mixed> $v
     * @return list<array<string, string>>
     */
    public static function bloky(array $v): array
    {
        $von = [];
        $bloky = $v['bloky'] ?? null;
        foreach (is_array($bloky) && array_is_list($bloky) ? $bloky : [] as $b) {
            if (!is_array($b)) {
                continue;
            }
            $t = [];
            foreach (self::POLIA_BLOKU as $k) {
                $t[$k] = self::text($b, $k);
            }
            if ($t['nadpis'] !== '' || $t['text'] !== '' || $t['obrazok'] !== '' || $t['odkaz'] !== '' || $t['subor'] !== '') {
                $von[] = $t;
            }
        }
        return $von;
    }

    /**
     * Hodnoty značiek {{nazov}}, {{uvod}}, {{bloky}} šablóny vlastnej stránky.
     * @param array<string, mixed> $v
     * @param array<string, array<string, mixed>> $weby
     * @return array<string, string>
     */
    public static function hodnoty(array $v, array $weby): array
    {
        $e = Py::escape(...);
        $klub = (string) ($weby['klub']['adresa'] ?? '');
        $web = $v['web'] ?? null;
        $strana = (string) ((is_string($web) ? $weby[$web]['adresa'] ?? null : null) ?? $klub) . (string) $v['slug'] . '/';
        $uvod = self::text($v, 'uvod');
        $bloky = '';
        foreach (self::bloky($v) as $b) {
            $casti = [];
            if ($b['nadpis'] !== '') {
                $casti[] = '<h2>' . $e($b['nadpis']) . '</h2>';
            }
            if ($b['obrazok'] !== '') {
                $casti[] = '<figure class="vl-obr"><img src="' . $e($klub . $b['obrazok']) . '" alt="' . $e($b['alt']) . '" loading="lazy" decoding="async"></figure>';
            }
            if ($b['text'] !== '') {
                $casti[] = '<div class="vl-text">' . Texty::odkazy($b['text'], $klub, $strana) . '</div>';
            }
            $akcie = [];
            if ($b['odkaz'] !== '') {
                $akcie[] = '<a class="ghost" href="' . $e($b['odkaz']) . '">' . $e($b['odkaz_text'] !== '' ? $b['odkaz_text'] : $b['odkaz']) . '</a>';
            }
            if ($b['subor'] !== '') {
                $casti_cesty = explode('/', $b['subor']);
                $akcie[] = '<a class="ghost" href="' . $e($klub . $b['subor']) . '" download>'
                    . $e($b['subor_text'] !== '' ? $b['subor_text'] : (string) end($casti_cesty)) . '</a>';
            }
            if ($akcie !== []) {
                $casti[] = '<p class="vl-akcie">' . implode(' ', $akcie) . '</p>';
            }
            $bloky .= "   <article class=\"vl-blok\">\n    " . implode("\n    ", $casti) . "\n   </article>\n";
        }
        return [
            'nazov' => $e(self::text($v, 'nazov') !== '' ? self::text($v, 'nazov') : (string) $v['slug']),
            'uvod' => $uvod !== '' ? '  <p class="vl-uvod">' . $e($uvod) . "</p>\n" : '',
            'bloky' => $bloky !== '' ? "  <div class=\"vl-bloky\">\n{$bloky}  </div>\n" : '',
        ];
    }

    /** @param array<string, mixed> $d */
    private static function text(array $d, string $kluc): string
    {
        return is_string($d[$kluc] ?? null) ? $d[$kluc] : '';
    }
}

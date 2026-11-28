<?php
declare(strict_types=1);

namespace Cergovrun\Generator;

use Cergovrun\Obsah\Clanok;
use RuntimeException;

/**
 * Preteky pridané v administrácii (krok 5 úprav): pretek v data/preteky.json, ktorého slug nie je kľúčom webu
 * v stranky.json. Taký pretek je web v podpriečinku webu klub (`<priečinok klubu>/<slug>/`, adresa = adresa klubu +
 * `<slug>/`) zo šablóny `_pretek` v stranky.json, s vlastnou kópiou spolocne/ a data/ a bez 404 (platí 404 klubu).
 * Rovnaké pravidlá má nastroje/zostav.py (nove_preteky, web_noveho_preteku), výstup sa porovnáva v GeneratorTest.
 */
final class NovyPretek
{
    public const SABLONA = '_pretek';
    public const MIN = 2;
    public const MAX = 40;

    /**
     * Adresy, ktoré slug nesmie mať (priečinky a stránky klubového webu, administrácia, budúce časti webu).
     * Ďalšie sa pridajú z stranky.json (výstupy a priečinky klubu, kľúče webov) v rezervovane().
     */
    public const REZERVOVANE = [
        'admin', 'app', 'api', 'assets', 'config', 'data', 'dist', 'en', 'galeria', 'klub', 'media', 'nahlad', 'novinky',
        'preteky', 'pretek', 'spolocne', 'stranky', 'vendor', 'vyvoj', 'vyzvy', 'zalohy', 'nastroje', 'www', 'mail',
        'sk', 'de', 'pl', 'cz', 'hu', 'static', 'subory', 'obrazky', 'uploads', 'login', 'prihlasenie',
    ];

    /** 2–40 znakov a-z, 0-9 a pomlčky medzi nimi (žiadne `.`, `/`, `\`, takže ani ../). */
    public static function jeSlug(mixed $slug): bool
    {
        return is_string($slug) && strlen($slug) >= self::MIN && strlen($slug) <= self::MAX
            && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) === 1;
    }

    /** Návrh slugu z názvu: bez diakritiky, [a-z0-9-], najviac 40 znakov. */
    public static function slugZNazvu(string $nazov): string
    {
        $s = Clanok::slug($nazov);
        if (strlen($s) > self::MAX) {
            $s = rtrim(substr($s, 0, self::MAX), '-');
        }
        return $s;
    }

    /**
     * Preteky z dát, ktoré nie sú webom v stranky.json: [[slug, pretek], …] v poradí dát (nove_preteky v Pythone).
     * Neplatný alebo opakovaný slug je chyba (do cesty a do data-web nesmie prejsť nič iné).
     * @param array<string, mixed> $stranky
     * @return list<array{0:string, 1:array<string, mixed>}>
     */
    public static function nove(array $stranky, mixed $preteky): array
    {
        if (!isset($stranky['klub'], $stranky[self::SABLONA]) || !is_array($preteky)) {
            return [];
        }
        $von = [];
        $videne = [];
        foreach ($preteky as $p) {
            $slug = is_array($p) ? ($p['slug'] ?? null) : null;
            if (is_string($slug) && array_key_exists($slug, $stranky) && !str_starts_with($slug, '_')) {
                continue;
            }
            if (!self::jeSlug($slug) || isset($videne[$slug])) {
                throw new RuntimeException('neplatný slug nového preteku: ' . (is_scalar($slug) ? (string) $slug : gettype($slug)));
            }
            $videne[$slug] = true;
            $von[] = [$slug, $p];
        }
        return $von;
    }

    /**
     * Konfigurácia webu nového preteku (web_noveho_preteku v Pythone). $en = anglické texty preteku alebo null;
     * kľúč `en` (len PHP generátor) má titul a popis z anglických textov, chýbajúce nahradí slovenský text.
     * @param array<string, mixed> $stranky
     * @param array<string, mixed> $pretek
     * @param array<string, mixed>|null $en
     * @return array<string, mixed>
     */
    public static function web(array $stranky, string $slug, array $pretek, ?array $en = null): array
    {
        $sablona = $stranky[self::SABLONA];
        $nazov = Py::pravda($pretek['nazov'] ?? null) ? (string) $pretek['nazov'] : $slug;
        $popis = Py::pravda($pretek['popis'] ?? null) ? (string) $pretek['popis'] : $nazov;
        $stranka = static fn (array $s, string $n, string $p): array => $s + ['titul' => $n . ' · Čergovrun', 'popis' => $p];
        $conf = [
            'priecinok' => self::priecinok($stranky, $slug),
            'subory' => [],
            'obrazok' => $sablona['obrazok'] ?? '',
            'stranky' => array_map(static fn (array $s): array => $stranka($s, $nazov, $popis), $sablona['stranky']),
            'vnoreny' => true,
        ];
        if (isset($sablona['en']) && is_array($sablona['en'])) {
            $nazovEn = is_string($en['nazov'] ?? null) && $en['nazov'] !== '' ? $en['nazov'] : $nazov;
            $popisEn = is_string($en['popis'] ?? null) && $en['popis'] !== '' ? $en['popis'] : $popis;
            $conf['en'] = $stranka($sablona['en'], $nazovEn, $popisEn);
        }
        return $conf;
    }

    /** Priečinok webu preteku v cieli zverejnenia aj náhľadu: <priečinok klubu>/<slug>. */
    public static function priecinok(array $stranky, string $slug): string
    {
        if (!self::jeSlug($slug)) {
            throw new RuntimeException('Neplatný slug preteku');
        }
        return (string) ($stranky['klub']['priecinok'] ?? 'klub') . '/' . $slug;
    }

    /**
     * Všetky rezervované adresy: zoznam REZERVOVANE, kľúče webov v stranky.json a weby.json, prvé časti výstupov
     * a obsahových priečinkov webu klub (novinky/, galeria/, 404.html → 404…).
     * @param array<string, mixed> $stranky
     * @param array<string, mixed> $weby
     * @return list<string>
     */
    public static function rezervovane(array $stranky, array $weby = []): array
    {
        $von = self::REZERVOVANE;
        foreach ([...array_keys($stranky), ...array_keys($weby)] as $k) {
            $von[] = (string) $k;
        }
        // prvé časti ciest v adresách webov (Netlify: /beh-hrebenom-cergova/ na tej istej doméne ako klub)
        foreach ($weby as $w) {
            $cesta = is_array($w) && is_string($w['adresa'] ?? null) ? (string) parse_url($w['adresa'], PHP_URL_PATH) : '';
            $von[] = explode('/', trim($cesta, '/'))[0];
        }
        $klub = is_array($stranky['klub'] ?? null) ? $stranky['klub'] : [];
        foreach ($klub['stranky'] ?? [] as $s) {
            $prva = explode('/', (string) ($s['vystup'] ?? ''))[0];
            $von[] = (string) preg_replace('/\.html$/', '', $prva);
        }
        foreach ($klub['subory'] ?? [] as $p) {
            $von[] = explode('/', (string) $p)[0];
        }
        return array_values(array_unique(array_filter($von, static fn (string $s): bool => $s !== '')));
    }

    /**
     * weby.json a (ak je) weby.netlify.json pod kľúčmi netlify-<web>: adresy ukážky na Netlify (preteky v podpriečinkoch
     * tej istej domény) sú pre nový pretek aj vlastnú stránku tiež obsadené.
     * @return array<string, mixed>
     */
    public static function webyAjNetlify(Generator $generator, string $zdroj): array
    {
        $weby = $generator->weby();
        if (is_file($zdroj . '/weby.netlify.json')) {
            foreach ($generator->weby($zdroj . '/weby.netlify.json') as $k => $w) {
                $weby['netlify-' . $k] = $w;
            }
        }
        return $weby;
    }

    /**
     * Chyba slugu nového preteku alebo null. $existujuce = slugy pretekov v DB (aj koncepty).
     * @param array<string, mixed> $stranky
     * @param array<string, mixed> $weby
     * @param list<string> $existujuce
     */
    public static function chybaSlugu(string $slug, array $stranky, array $weby, array $existujuce): ?string
    {
        if (!self::jeSlug($slug)) {
            return 'Adresa smie mať 2 až 40 znakov: malé písmená bez diakritiky, číslice a pomlčky medzi nimi.';
        }
        if (in_array($slug, self::rezervovane($stranky, $weby), true)) {
            return 'Adresa „' . $slug . '“ je vyhradená pre inú časť webu. Zvoľte inú.';
        }
        if (in_array($slug, $existujuce, true)) {
            return 'Pretek s adresou „' . $slug . '“ už existuje. Zvoľte inú.';
        }
        return null;
    }
}

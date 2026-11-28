<?php
declare(strict_types=1);

namespace Cergovrun\Generator;

/**
 * Menu a pätička rámu z nastavení „Vzhľad webu“ (krok 11). Čisté funkcie bez DB: vstup sú normalizované polia
 * z Nastavenia (alebo z `nastavenia.json` v dátach), výstup HTML, ktoré Generator vloží do hotovej stránky.
 *
 * Bez nastavení sa nič z toho nevolá (výstup je bajtovo ako zo zostav.py). Menu a pätička sa vkladajú až do hotového
 * HTML, takže text z nastavení nikdy neprejde cez Sablona::dopln (značky `{{…}}` v ňom nič nerobia); každý text a adresa
 * ide cez Py::escape.
 */
final class Vzhlad
{
    /**
     * Stránky, ktoré sa dajú dať do menu: kľúč => [web, cesta na webe, SK názov, EN názov].
     * Cieľové stránky klubu ostávajú SK aj z anglického menu (EN má len Beh hrebeňom).
     * @var array<string, array{0:string, 1:string, 2:string, 3:string}>
     */
    public const STRANKY = [
        'uvod' => ['klub', '', 'Úvod', 'Home'],
        'preteky' => ['klub', '#preteky', 'Preteky', 'Races'],
        'novinky' => ['klub', 'novinky/', 'Novinky', 'News'],
        'vyzvy' => ['klub', 'vyzvy/', 'Výzvy', 'Challenges'],
        'galeria' => ['klub', 'galeria/', 'Galéria', 'Gallery'],
        'klub' => ['klub', 'klub/', 'O klube', 'About the club'],
        'hreben' => ['hreben', '', 'Beh hrebeňom Čergova', 'Ridge Run of Čergov'],
        'umirak' => ['umirak', '', 'Čergovský umirak', 'Čergovský umirak'],
    ];

    /** Menu zo šablóny `ram.html` (poradie rovnaké); používa sa pre anglické stránky bez vlastného menu. */
    public const PREDVOLENE_MENU = ['preteky', 'novinky', 'vyzvy', 'galeria', 'klub'];

    /** Druhy položky menu: stránka webu, vlastný odkaz (URL alebo relatívna cesta), kotva na stránke webu. */
    public const TYPY = ['stranka', 'odkaz', 'kotva'];
    public const MAX_KOTVA = 60;

    /** Kotva (`#id` na stránke): malé písmená a číslice, oddelené pomlčkami. */
    public static function jeKotva(string $k): bool
    {
        return strlen($k) <= self::MAX_KOTVA && preg_match('~^[a-z0-9]+(?:-[a-z0-9]+)*$~D', $k) === 1;
    }

    /**
     * Relatívna cesta bez schémy: `/cesta`, `cesta/`, `#kotva`, `cesta/#kotva`, `?x=1`. Nie `//host`, nie `javascript:`
     * (dvojbodka je zakázaná v celej ceste, takže schému nemožno dopísať ani za lomítko).
     */
    public static function jeCesta(string $c): bool
    {
        return $c !== '' && strlen($c) <= self::MAX_URL && !str_starts_with($c, '//')
            && preg_match('~^[A-Za-z0-9/._\~%+\-?=&#]+$~D', $c) === 1;
    }

    /** Adresa vlastného odkazu v menu: http/https alebo relatívna cesta. */
    public static function jeAdresaMenu(string $a): bool
    {
        return self::jeUrl($a) || self::jeCesta($a);
    }

    /**
     * Jedna položka menu v kanonickom tvare. Stránka webu má len kľúče stranka, sk, en (ako pred pridaním odkazov a kotiev,
     * aby sa uložené dáta a export nezmenili); odkaz a kotva majú navyše typ a url / kotva. null = neplatná kombinácia.
     * @return array<string, string>|null
     */
    public static function polozka(string $typ, string $stranka, string $url, string $kotva, string $sk, string $en): ?array
    {
        if ($typ === 'stranka' && isset(self::STRANKY[$stranka])) {
            return ['stranka' => $stranka, 'sk' => $sk !== '' ? $sk : self::STRANKY[$stranka][2], 'en' => $en];
        }
        if ($typ === 'kotva' && isset(self::STRANKY[$stranka]) && self::jeKotva($kotva)) {
            return ['typ' => 'kotva', 'stranka' => $stranka, 'kotva' => $kotva, 'sk' => $sk !== '' ? $sk : self::STRANKY[$stranka][2], 'en' => $en];
        }
        if ($typ === 'odkaz' && $sk !== '' && self::jeAdresaMenu($url)) {
            return ['typ' => 'odkaz', 'stranka' => '', 'url' => $url, 'sk' => $sk, 'en' => $en];
        }
        return null;
    }

    /** Spoločný kľúč položky (na spárovanie anglických názvov medzi webmi). @param array<string, string> $p */
    public static function kluc(array $p): string
    {
        return ($p['typ'] ?? 'stranka') . '|' . $p['stranka'] . '|' . ($p['kotva'] ?? '') . '|' . ($p['url'] ?? '');
    }

    /**
     * Cieľová adresa položky; vlastný odkaz sa vráti tak, ako je (relatívna cesta ostane relatívna k aktuálnej stránke).
     * @param array<string, string> $p
     * @param array<string, array<string, mixed>> $weby
     */
    public static function adresa(array $p, array $weby): string
    {
        if (($p['typ'] ?? 'stranka') === 'odkaz') {
            return $p['url'];
        }
        [$web, $cesta] = self::STRANKY[$p['stranka']];
        $zaklad = (string) ($weby[$web]['adresa'] ?? '/');
        if (($p['typ'] ?? 'stranka') === 'kotva') {
            return $zaklad . explode('#', $cesta)[0] . '#' . $p['kotva'];
        }
        return $zaklad . $cesta;
    }

    public const PATIKA_TEXT_SK = 'Čergovrun · Čergov v nohách. Šicko do kopca.';
    public const PATIKA_TEXT_EN = 'Čergovrun · Čergov in our legs. All uphill.';

    public const MAX_POLOZIEK = 8;
    public const MAX_ODKAZOV = 4;
    public const MAX_NAZOV = 40;
    public const MAX_TEXT = 200;
    public const MAX_URL = 300;

    /** Adresa smie byť len http alebo https (žiadne javascript:, data:, mailto: ani relatívne cesty). */
    public static function jeUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > self::MAX_URL || preg_match('~^https?://[^\s<>"\'\\\\\x00-\x1f\x7f]+$~Di', $url) !== 1) {
            return false;
        }
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '';
    }

    /**
     * Položky menu z uložených dát; neznáme stránky a nesprávne tvary sa zahodia. null = menu nie je nastavené.
     * Položka bez `typ` je stránka webu (formát pred pridaním odkazov a kotiev).
     * @return list<array<string, string>>|null
     */
    public static function menuZDat(mixed $data): ?array
    {
        if (!is_array($data) || !array_is_list($data)) {
            return null;
        }
        $r = static fn (mixed $v): string => is_string($v) ? $v : '';
        $von = [];
        foreach ($data as $p) {
            if (!is_array($p)) {
                continue;
            }
            $typ = is_string($p['typ'] ?? null) ? $p['typ'] : 'stranka';
            $polozka = self::polozka($typ, $r($p['stranka'] ?? null), $r($p['url'] ?? null), $r($p['kotva'] ?? null), $r($p['sk'] ?? null), $r($p['en'] ?? null));
            if ($polozka !== null) {
                $von[] = $polozka;
            }
        }
        return $von === [] ? null : $von;
    }

    /**
     * Pätička z uložených dát (všetky polia reťazce, neplatné adresy preč). null = pätička nie je nastavená.
     * @return array{text:array{sk:string,en:string}, kontakt:array{sk:string,en:string}, adresa:array{sk:string,en:string},
     *   siete:array{facebook:string,instagram:string,strava:string}, odkazy:list<array{sk:string,en:string,url:string}>}|null
     */
    public static function patikaZDat(mixed $data): ?array
    {
        if (!is_array($data)) {
            return null;
        }
        $dvojica = static function (mixed $v): array {
            $v = is_array($v) ? $v : [];
            return ['sk' => is_string($v['sk'] ?? null) ? $v['sk'] : '', 'en' => is_string($v['en'] ?? null) ? $v['en'] : ''];
        };
        $siete = [];
        foreach (['facebook', 'instagram', 'strava'] as $s) {
            $u = is_array($data['siete'] ?? null) && is_string($data['siete'][$s] ?? null) ? $data['siete'][$s] : '';
            $siete[$s] = self::jeUrl($u) ? $u : '';
        }
        $odkazy = [];
        foreach (is_array($data['odkazy'] ?? null) ? $data['odkazy'] : [] as $o) {
            if (is_array($o) && is_string($o['url'] ?? null) && self::jeUrl($o['url']) && is_string($o['sk'] ?? null) && $o['sk'] !== '') {
                $odkazy[] = ['sk' => $o['sk'], 'en' => is_string($o['en'] ?? null) ? $o['en'] : '', 'url' => $o['url']];
            }
        }
        $p = ['text' => $dvojica($data['text'] ?? null), 'kontakt' => $dvojica($data['kontakt'] ?? null),
            'adresa' => $dvojica($data['adresa'] ?? null), 'siete' => $siete, 'odkazy' => $odkazy];
        return self::jePrazdna($p) ? null : $p;
    }

    /** @param array<string, mixed> $p */
    public static function jePrazdna(array $p): bool
    {
        return implode('', [...array_values($p['text']), ...array_values($p['kontakt']), ...array_values($p['adresa']),
            ...array_values($p['siete'])]) === '' && $p['odkazy'] === [];
    }

    /**
     * Predvolené menu zo šablóny ako položky (pre anglické stránky bez vlastného menu a pre formulár v administrácii).
     * Posledná je kotva „2 %“ na časť o dani v sekcii O klube (rovnako ako v `ram.html`).
     * @return list<array<string, string>>
     */
    public static function predvoleneMenu(): array
    {
        $menu = array_map(static fn (string $k): array => ['stranka' => $k, 'sk' => self::STRANKY[$k][2], 'en' => ''], self::PREDVOLENE_MENU);
        $menu[] = ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'en' => ''];
        return $menu;
    }

    /**
     * Do hotovej stránky vloží menu a prepínač jazyka. $polozky = null: menu zo šablóny ostane, len sa pridá prepínač.
     * @param list<array{stranka:string, sk:string, en:string}>|null $polozky
     * @param array<string, array<string, mixed>> $weby
     * @param string $prepinac 'en' = odkaz na anglickú verziu, 'sk' = odkaz na slovenskú, '' = bez prepínača
     */
    public static function nav(string $html, ?array $polozky, string $jazyk, array $weby, string $prepinac): string
    {
        $en = $jazyk === 'en';
        $vysledok = preg_replace_callback('~<nav aria-label="[^"]*" id="menu">(.*?)</nav>~s',
            static function (array $m) use ($polozky, $en, $weby, $prepinac): string {
                $vnutro = $m[1];
                if ($polozky !== null) {
                    $a = '';
                    foreach ($polozky as $p) {
                        $jeStranka = ($p['typ'] ?? 'stranka') === 'stranka';
                        $sk = $jeStranka ? self::STRANKY[$p['stranka']][2] : $p['sk'];
                        // anglický základ má len stránka webu; odkaz a kotva bez EN názvu použijú slovenský
                        $anglicky = $jeStranka ? self::STRANKY[$p['stranka']][3] : $p['sk'];
                        $nazov = $en ? ($p['en'] !== '' ? $p['en'] : $anglicky) : ($p['sk'] !== '' ? $p['sk'] : $sk);
                        $a .= '<a href="' . Py::escape(self::adresa($p, $weby)) . '">' . Py::escape($nazov) . '</a>';
                    }
                    $vnutro = "\n   " . $a . "\n  ";
                }
                // Prepínač jazyka je hneď za menu (nie v ňom), aby bol viditeľný aj na mobile, kde je menu schované pod ☰
                $odkaz = match ($prepinac) {
                    'en' => '<a class="lang" href="en/" hreflang="en" lang="en" aria-label="English version">EN</a>',
                    'sk' => '<a class="lang" href="./" hreflang="sk" lang="sk" aria-label="Slovenská verzia">SK</a>',
                    default => '',
                };
                return '<nav aria-label="' . ($en ? 'Main menu' : 'Hlavné menu') . '" id="menu">' . $vnutro . '</nav>' . $odkaz;
            }, $html);
        if ($vysledok === null) {
            throw new \RuntimeException('Chyba regulárneho výrazu: ' . preg_last_error_msg());
        }
        return $vysledok;
    }

    /**
     * Nahradí pätičku stránky (`<footer>…</footer>`) pätičkou z nastavení. Zachová atribúty značky `footer`
     * (id úvodu klubu) a veľký nadpis úvodu (`div.big`); odkaz „Späť na úvod“ dá len tam, kde ho mala pôvodná pätička.
     * @param array<string, mixed> $p z patikaZDat
     * @param array<string, array<string, mixed>> $weby
     */
    public static function patika(string $html, array $p, string $jazyk, array $weby): string
    {
        $en = $jazyk === 'en';
        $vysledok = preg_replace_callback('~<footer\b([^>]*)>(.*?)</footer>~s',
            static function (array $m) use ($p, $en, $weby): string {
                $vyber = static fn (array $d): string => $en && $d['en'] !== '' ? $d['en'] : $d['sk'];
                $big = preg_match('~<div class="big">.*?</div>~s', $m[2], $b) === 1 ? "\n  " . $b[0] : '';
                $text = $vyber($p['text']);
                $cast = ['<span>' . Py::escape($text !== '' ? $text : ($en ? self::PATIKA_TEXT_EN : self::PATIKA_TEXT_SK)) . '</span>'];
                foreach (['kontakt', 'adresa'] as $pole) {
                    if ($vyber($p[$pole]) !== '') {
                        $cast[] = '<span class="' . $pole . '">' . Py::escape($vyber($p[$pole])) . '</span>';
                    }
                }
                // odkazy sú priame deti `.foot` (flex s medzerou), v samostatných riadkoch, nie zlepené v jednom
                foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram', 'strava' => 'Strava'] as $k => $nazov) {
                    if ($p['siete'][$k] !== '') {
                        $cast[] = '<a href="' . Py::escape($p['siete'][$k]) . '" rel="noopener" aria-label="' . $nazov . '">' . $nazov . '</a>';
                    }
                }
                foreach ($p['odkazy'] as $o) {
                    $cast[] = '<a href="' . Py::escape($o['url']) . '" rel="noopener">' . Py::escape($en && $o['en'] !== '' ? $o['en'] : $o['sk']) . '</a>';
                }
                if (str_contains($m[2], 'Späť na úvod')) {
                    $cast[] = '<a href="' . Py::escape((string) ($weby['klub']['adresa'] ?? '/')) . '">' . ($en ? 'Back to home' : 'Späť na úvod') . '</a>';
                }
                return '<footer' . $m[1] . ">\n <div class=\"foot\">" . $big . "\n  " . implode("\n  ", $cast) . "\n </div>\n</footer>";
            }, $html);
        if ($vysledok === null) {
            throw new \RuntimeException('Chyba regulárneho výrazu: ' . preg_last_error_msg());
        }
        return $vysledok;
    }
}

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
    public static function polozka(string $typ, string $stranka, string $url, string $kotva, string $sk, string $en, bool $zvyraznit = false): ?array
    {
        $p = null;
        if ($typ === 'stranka' && isset(self::STRANKY[$stranka])) {
            $p = ['stranka' => $stranka, 'sk' => $sk !== '' ? $sk : self::STRANKY[$stranka][2], 'en' => $en];
        } elseif ($typ === 'stranka' && self::jeVlastna($stranka) && $sk !== '') {
            $p = ['stranka' => $stranka, 'sk' => $sk, 'en' => $en]; // vlastná stránka (úprava 8): názov je vždy uložený
        } elseif ($typ === 'kotva' && isset(self::STRANKY[$stranka]) && self::jeKotva($kotva)) {
            $p = ['typ' => 'kotva', 'stranka' => $stranka, 'kotva' => $kotva, 'sk' => $sk !== '' ? $sk : self::STRANKY[$stranka][2], 'en' => $en];
        } elseif ($typ === 'odkaz' && $sk !== '' && self::jeAdresaMenu($url)) {
            $p = ['typ' => 'odkaz', 'stranka' => '', 'url' => $url, 'sk' => $sk, 'en' => $en];
        }
        // zvýraznenie (trieda `zvyraznene`) je v dátach len keď je zapnuté: položky bez neho ostanú v starom tvare
        if ($p !== null && $zvyraznit) {
            $p['zvyraznit'] = true;
        }
        return $p;
    }

    /** Kľúč položky menu pre vlastnú stránku z blokov: `vlastna:<id riadka>` (adresa stránky sa môže zmeniť). */
    public static function jeVlastna(string $stranka): bool
    {
        return preg_match('~^vlastna:[1-9][0-9]{0,9}$~D', $stranka) === 1;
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
    public static function adresa(array $p, array $weby, array $vlastne = []): string
    {
        if (($p['typ'] ?? 'stranka') === 'odkaz') {
            return $p['url'];
        }
        [$web, $cesta] = (self::STRANKY + $vlastne)[$p['stranka']] ?? ['klub', ''];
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
            $polozka = self::polozka($typ, $r($p['stranka'] ?? null), $r($p['url'] ?? null), $r($p['kotva'] ?? null), $r($p['sk'] ?? null), $r($p['en'] ?? null), ($p['zvyraznit'] ?? null) === true);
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
            if (is_array($o) && is_string($o['url'] ?? null) && self::jeAdresaMenu($o['url']) && is_string($o['sk'] ?? null) && $o['sk'] !== '') {
                $odkazy[] = ['sk' => $o['sk'], 'en' => is_string($o['en'] ?? null) ? $o['en'] : '', 'url' => $o['url']];
            }
        }
        $p = ['text' => $dvojica($data['text'] ?? null), 'kontakt' => $dvojica($data['kontakt'] ?? null),
            'adresa' => $dvojica($data['adresa'] ?? null), 'siete' => $siete, 'odkazy' => $odkazy];
        return self::jePrazdna($p) ? null : $p;
    }

    // ---------- sekcie hlavnej stránky (krok 4 úprav administrácie) ----------

    /**
     * Šablóny, ktorých sekcie (`<section>` priamo v `<main>`) sa dajú preusporiadať a skryť: hlavná stránka klubu a stránka
     * preteku (spoločná pre Beh hrebeňom aj Umirak, aj s anglickou verziou). Sekcie nemajú osobitné značky: poznajú sa
     * podľa `id` (úvodný panel bez `id` podľa triedy `hero`), takže šablóny ostávajú bez zmeny.
     */
    public const SEKCIE_SABLONY = ['klub/uvod.html', 'pretek/pretek.html'];

    /** Názvy sekcií po slovensky (id => názov); neznáme id sa v administrácii zobrazí svojím id. */
    public const NAZVY_SEKCII = [
        'preteky' => 'Preteky',
        'novinky' => 'Novinky',
        'challenge' => 'Výzvy (Behaj Čergov)',
        'galeria' => 'Galéria',
        'trat' => 'Trať (mapa, profil, občerstvovačky)',
        'info' => 'Propozície, harmonogram a doprava',
        'vysledky' => 'Traťové rekordy a archív výsledkov',
        'partneri' => 'Organizátori a partneri',
    ];

    /** Úvodný panel (`hero`): obsahuje hlavný nadpis stránky, preto ostáva vždy prvý a viditeľný. */
    public const SEKCIA_PEVNA = 'hero';

    public static function jeIdSekcie(string $id): bool
    {
        return preg_match('~^[a-z][a-z0-9-]{0,39}$~D', $id) === 1;
    }

    /**
     * Rozloží `<main>` šablóny na bloky: každý blok je jedna `<section>` na najvyššej úrovni spolu s medzerami a komentárom
     * pred ňou, takže zloženie blokov v pôvodnom poradí dá bajtovo pôvodný text. null = neočakávaná štruktúra
     * (bez `<main>`, nevyvážené `<section>`), vtedy sa nič nemení.
     * @return array{pred:string, bloky:list<array{id:string, pevna:bool, text:string}>, zadok:string, po:string}|null
     */
    public static function rozloz(string $obsah): ?array
    {
        if (preg_match('~<main\b[^>]*>~', $obsah, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $od = $m[0][1] + strlen($m[0][0]);
        $do = strpos($obsah, '</main>', $od);
        if ($do === false) {
            return null;
        }
        $vnutro = substr($obsah, $od, $do - $od);
        if (preg_match_all('~<(/?)section\b[^>]*>~', $vnutro, $t, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return null;
        }
        $bloky = [];
        $hlbka = 0;
        $otvaracia = '';
        $zaciatok = 0;
        foreach ($t as $z) {
            [$znacka, $poz] = $z[0];
            if ($z[1][0] !== '/') {
                if ($hlbka === 0) {
                    $otvaracia = $znacka;
                }
                $hlbka++;
                continue;
            }
            if (--$hlbka < 0) {
                return null;
            }
            if ($hlbka === 0) {
                $koniec = $poz + strlen($znacka);
                $id = preg_match('~\sid="([^"]*)"~', $otvaracia, $i) === 1 ? $i[1] : '';
                if ($id === '' && preg_match('~\sclass="[^"]*\bhero\b[^"]*"~', $otvaracia) === 1) {
                    $id = self::SEKCIA_PEVNA;
                }
                $bloky[] = ['id' => $id, 'pevna' => $id === '' || $id === self::SEKCIA_PEVNA, 'text' => substr($vnutro, $zaciatok, $koniec - $zaciatok)];
                $zaciatok = $koniec;
            }
        }
        if ($hlbka !== 0) {
            return null;
        }
        return ['pred' => substr($obsah, 0, $od), 'bloky' => $bloky, 'zadok' => substr($vnutro, $zaciatok), 'po' => substr($obsah, $do)];
    }

    /**
     * Id sekcií, ktoré sa dajú presúvať a skrývať, v poradí šablóny. Prázdne pole = šablóna sa nedá spracovať
     * alebo sú id sekcií nejednoznačné.
     * @return list<string>
     */
    public static function idSekcii(string $obsah): array
    {
        $r = self::rozloz($obsah);
        $ids = [];
        foreach ($r['bloky'] ?? [] as $b) {
            if (!$b['pevna']) {
                $ids[] = $b['id'];
            }
        }
        return count(array_unique($ids)) === count($ids) ? $ids : [];
    }

    /**
     * Uložené nastavenie zlúčené s id sekcií šablóny: poradie podľa nastavenia, neznáme id sa zahodia, sekcia, ktorú
     * nastavenie nepozná (pribudla v šablóne), sa vloží na svoje miesto z šablóny a je viditeľná.
     * @param list<string> $ids id sekcií šablóny v jej poradí
     * @param list<array{id:string, zobraz:bool}>|null $nastavenie
     * @return list<array{id:string, zobraz:bool}>
     */
    public static function zlucSekcie(array $ids, ?array $nastavenie): array
    {
        $von = [];
        $videne = [];
        foreach ($nastavenie ?? [] as $s) {
            if (in_array($s['id'], $ids, true) && !isset($videne[$s['id']])) {
                $videne[$s['id']] = true;
                $von[] = ['id' => $s['id'], 'zobraz' => $s['zobraz']];
            }
        }
        foreach ($ids as $k => $id) {
            if (!isset($videne[$id])) {
                array_splice($von, min($k, count($von)), 0, [['id' => $id, 'zobraz' => true]]);
            }
        }
        return $von;
    }

    /**
     * Sekcie z uložených dát (`[{id, zobraz}]`); nesprávne tvary a opakované id sa zahodia. null = nenastavené.
     * @return list<array{id:string, zobraz:bool}>|null
     */
    public static function sekcieZDat(mixed $data): ?array
    {
        if (!is_array($data) || !array_is_list($data)) {
            return null;
        }
        $von = [];
        $videne = [];
        foreach ($data as $p) {
            if (is_array($p) && is_string($p['id'] ?? null) && self::jeIdSekcie($p['id']) && !isset($videne[$p['id']])) {
                $videne[$p['id']] = true;
                $von[] = ['id' => $p['id'], 'zobraz' => ($p['zobraz'] ?? true) !== false];
            }
        }
        return $von === [] ? null : $von;
    }

    /**
     * Konečné poradie blokov stránky: pevné bloky (úvodný panel) ostanú na svojich miestach, ostatné sa uložia do
     * ostatných miest podľa nastavenia.
     * @param list<array{id:string, zobraz:bool}> $nastavenie
     * @return list<array{id:string, pevna:bool, zobraz:bool, text:string}>|null
     */
    private static function usporiadaj(string $obsah, array $nastavenie): ?array
    {
        $r = self::rozloz($obsah);
        $ids = self::idSekcii($obsah);
        if ($r === null || $ids === []) {
            return null;
        }
        $podlaId = [];
        foreach ($r['bloky'] as $b) {
            $podlaId[$b['id']] = $b;
        }
        $poradie = self::zlucSekcie($ids, $nastavenie);
        $von = [];
        $i = 0;
        foreach ($r['bloky'] as $b) {
            if ($b['pevna']) {
                $von[] = ['id' => $b['id'], 'pevna' => true, 'zobraz' => true, 'text' => $b['text']];
                continue;
            }
            $s = $poradie[$i++];
            $von[] = ['id' => $s['id'], 'pevna' => false, 'zobraz' => $s['zobraz'], 'text' => $podlaId[$s['id']]['text']];
        }
        return $von;
    }

    /**
     * Preusporiada a skryje sekcie šablóny podľa nastavenia. Skrytá sekcia dostane atribút `hidden` (`styly.css` ju
     * schová cez display:none) a ostáva v HTML, lebo skripty stránok (uvod.js, pretek.js) plnia prvky podľa id
     * a bez nich by spadli. Pri nezmenenom poradí a všetkých viditeľných sekciách vráti text bajtovo rovnaký.
     * @param list<array{id:string, zobraz:bool}> $nastavenie
     */
    public static function sekcie(string $obsah, array $nastavenie): string
    {
        $bloky = self::usporiadaj($obsah, $nastavenie);
        $r = self::rozloz($obsah);
        if ($bloky === null || $r === null) {
            return $obsah;
        }
        $von = $r['pred'];
        foreach ($bloky as $b) {
            $von .= $b['zobraz'] ? $b['text'] : (string) preg_replace('~<section\b([^>]*)>~', '<section$1 hidden>', $b['text'], 1);
        }
        return $von . $r['zadok'] . $r['po'];
    }

    /**
     * Poradie sekcií stránky pre náhľad v administrácii (vrátane pevného úvodného panelu).
     * @param list<array{id:string, zobraz:bool}> $nastavenie
     * @return list<array{id:string, pevna:bool, zobraz:bool}>
     */
    public static function nahladPoradia(string $obsah, array $nastavenie): array
    {
        return array_map(static fn (array $b): array => ['id' => $b['id'], 'pevna' => $b['pevna'], 'zobraz' => $b['zobraz']],
            self::usporiadaj($obsah, $nastavenie) ?? []);
    }

    /**
     * Položky menu, ktoré vedú na kotvu (`#id`) skrytej sekcie hlavnej stránky webu: po zverejnení by odkaz nikam neskočil.
     * Vlastné odkazy sa nekontrolujú.
     * @param array<string, list<string>> $skryte web => id skrytých sekcií jeho hlavnej stránky
     * @param array<string, list<array<string, string>>> $menu web, v ktorého menu položka je => položky menu
     * @param array<string, string> $nazvyWebov kľúč webu => názov
     * @return list<string>
     */
    public static function kotvyNaSkryte(array $skryte, array $menu, array $nazvyWebov): array
    {
        $von = [];
        foreach ($menu as $webMenu => $polozky) {
            foreach ($polozky as $p) {
                $typ = $p['typ'] ?? 'stranka';
                if ($typ === 'odkaz' || !isset(self::STRANKY[$p['stranka']])) {
                    continue;
                }
                [$web, $cesta, $sk] = self::STRANKY[$p['stranka']];
                $cast = explode('#', $cesta, 2);
                $kotva = $typ === 'kotva' ? ($p['kotva'] ?? '') : ($cast[1] ?? '');
                if ($cast[0] === '' && $kotva !== '' && in_array($kotva, $skryte[$web] ?? [], true)) {
                    $von[] = 'Menu webu „' . ($nazvyWebov[$webMenu] ?? $webMenu) . '“: položka „' . (($p['sk'] ?? '') !== '' ? $p['sk'] : $sk)
                        . '“ vedie na skrytú sekciu „' . (self::NAZVY_SEKCII[$kotva] ?? $kotva) . '“ na hlavnej stránke webu „'
                        . ($nazvyWebov[$web] ?? $web) . '“, takže po kliknutí nikam neskočí.';
                }
            }
        }
        return $von;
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
        $menu[] = ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'en' => '', 'zvyraznit' => true];
        return $menu;
    }

    /**
     * Do hotovej stránky vloží menu a prepínač jazyka. $polozky = null: menu zo šablóny ostane, len sa pridá prepínač.
     * @param list<array{stranka:string, sk:string, en:string}>|null $polozky
     * @param array<string, array<string, mixed>> $weby
     * @param string $prepinac 'en' = odkaz na anglickú verziu, 'sk' = odkaz na slovenskú, '' = bez prepínača
     */
    public static function nav(string $html, ?array $polozky, string $jazyk, array $weby, string $prepinac, array $vlastne = []): string
    {
        $en = $jazyk === 'en';
        $mapa = self::STRANKY + $vlastne;
        $vysledok = preg_replace_callback('~<nav aria-label="[^"]*" id="menu">(.*?)</nav>~s',
            static function (array $m) use ($polozky, $en, $weby, $prepinac, $mapa, $vlastne): string {
                $vnutro = $m[1];
                if ($polozky !== null) {
                    $a = '';
                    foreach ($polozky as $p) {
                        $jeStranka = ($p['typ'] ?? 'stranka') === 'stranka';
                        $sk = $jeStranka ? $mapa[$p['stranka']][2] : $p['sk'];
                        // anglický základ má len stránka webu; odkaz a kotva bez EN názvu použijú slovenský
                        $anglicky = $jeStranka ? $mapa[$p['stranka']][3] : $p['sk'];
                        $nazov = $en ? ($p['en'] !== '' ? $p['en'] : $anglicky) : ($p['sk'] !== '' ? $p['sk'] : $sk);
                        $a .= '<a ' . (($p['zvyraznit'] ?? false) === true ? 'class="zvyraznene" ' : '') . 'href="' . Py::escape(self::adresa($p, $weby, $vlastne)) . '">' . Py::escape($nazov) . '</a>';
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

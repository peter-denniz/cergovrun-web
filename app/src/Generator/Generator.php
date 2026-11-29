<?php
declare(strict_types=1);

namespace Cergovrun\Generator;

use Cergovrun\Obsah\Preklad;
use Cergovrun\Obsah\Typy;
use RuntimeException;
use Throwable;

/**
 * Generátor statických webov, prepis nastroje/zostav.py (výstup musí byť bajtovo rovnaký, overuje GeneratorTest).
 * Šablóny, rám a spoločné súbory berie zo $zdroj (koreň repa), obsah `data/` zo $zdrojDat: buď `data/` repa,
 * alebo priečinok, do ktorého ho práve vyexportovala DB (Obsah\Export).
 *
 * zostav() a spoj() robia presne to, čo rovnomenné funkcie v Pythone (prepíšu cieľ na mieste);
 * zverejni() je to isté ako `zostav.py [--spoj]`, ale cez dočasný priečinok a premenovanie (pre zverejnenie, krok 5).
 */
final class Generator
{
    private readonly string $zdrojDat;
    /** @var array<string, mixed>|null */
    private ?array $nastavenia = null;
    /** @var array<string, mixed>|null */
    private ?array $texty = null;
    /** @var array<string, array{0:string, 1:string, 2:string, 3:string}>|null */
    private ?array $vlastneMenu = null;

    public function __construct(private readonly string $zdroj, ?string $zdrojDat = null)
    {
        $this->zdrojDat = $zdrojDat ?? $zdroj . '/data';
    }

    /** @return array<string, mixed> */
    public function stranky(): array
    {
        return Py::citajJson($this->zdroj . '/stranky/stranky.json');
    }

    /** @return array<string, array<string, mixed>> */
    public function weby(?string $subor = null): array
    {
        return Py::citajJson($subor ?? $this->zdroj . '/weby.json');
    }

    /** Kópia weby.json s lokálnymi adresami http://localhost:<port>/ (adresy_nahladu). */
    public static function adresyNahladu(array $weby, array $stranky): array
    {
        $von = [];
        foreach ($weby as $k => $v) {
            $v['adresa'] = 'http://localhost:' . self::povinne(self::povinne($stranky, (string) $k), 'nahlad') . '/';
            $von[$k] = $v;
        }
        return $von;
    }

    /** HTML jednej stránky z rámu (stranka() v Pythone). */
    public function stranka(string $ram, string $web, array $s, array $weby, mixed $obrazok = ''): string
    {
        $vystup = (string) self::povinne($s, 'vystup');
        $hlbka = substr_count($vystup, '/');
        $webyJson = str_replace('</', '<\\/', Py::jsonDumps($weby));
        $obsah = Py::citajText($this->zdroj . '/stranky/' . self::povinne($s, 'sablona'));
        // Poradie a skrytie sekcií hlavnej stránky (len PHP generátor, ako menu): bez nastavenia sa nič nemení
        $sekcie = Vzhlad::sekcieZDat($this->nastavenia()['sekcie'][$web] ?? null);
        if ($sekcie !== null && in_array($s['sablona'], Vzhlad::SEKCIE_SABLONY, true)) {
            $obsah = Vzhlad::sekcie($obsah, $sekcie);
        }
        $adresa = (string) self::povinne(self::povinne($weby, $web), 'adresa');
        // Texty stránok z administrácie (stranky/polia.json + texty.json v dátach): bez prepisov platia predvolené,
        // takže výstup ostáva bajtovo ako zo zostav.py
        $prepis = Texty::prepis($this->texty(), $web, $vystup);
        if (Py::pravda($s['chyba'] ?? null)) {
            // stránku chyby server vráti na ľubovoľnej adrese, preto relatívne cesty berie od koreňa webu
            $cesta = Py::urlsplit($adresa)['path'];
            $base = '<base href="' . Py::escape($cesta !== '' ? $cesta : '/') . "\">\n";
        } else {
            // stránka v podpriečinku (novinky/) berie spoločné súbory a dáta z koreňa webu
            $base = $hlbka ? '<base href="' . str_repeat('../', $hlbka) . "\">\n" : '';
        }
        $obrazok = array_key_exists('obrazok', $s) ? $s['obrazok'] : $obrazok;
        $strana = $adresa . Py::regex('~(^|/)index\.html$~', '$1', $vystup);
        if (Py::pravda($prepis['obrazok'] ?? null)) {
            $obrazok = 'klub ' . $prepis['obrazok']; // knižnica médií a galéria sú na webe klubu
        }
        $css = '';
        foreach ($s['css'] ?? [] as $c) {
            $css .= "<link rel=\"stylesheet\" href=\"stranky/{$c}\">\n";
        }
        $skripty = '';
        foreach ($s['js'] ?? [] as $j) {
            $skripty .= "<script src=\"stranky/{$j}\"></script>\n";
        }
        $en = ($s['jazyk'] ?? '') === 'en';
        $vlozene = '';
        foreach ($en ? ($s['data'] ?? []) : [] as $meno) {
            $vlozene .= $this->vlozeneData((string) $meno);
        }
        $hodnoty = [
            'web' => $web,
            'titul' => Py::escape(Texty::hodnota($prepis, 'titul', (string) self::povinne($s, 'titul'))),
            'popis' => Py::escape(Texty::hodnota($prepis, 'popis', (string) self::povinne($s, 'popis'))),
            'hlava' => Py::pravda($s['chyba'] ?? null) ? "<meta name=\"robots\" content=\"noindex\">\n" : '',
            'adresa' => Py::escape($strana),
            'obrazok' => Py::pravda($obrazok) ? Py::escape(Sablona::absolutna($weby, (string) $obrazok)) : '',
            'base' => $base,
            'css' => $css,
            'obsah' => Sablona::dopln($obsah, Texty::sablona($this->polia(), (string) $s['sablona'], $prepis, (string) self::povinne(self::povinne($weby, 'klub'), 'adresa'), $strana)
                + (is_array($s['vlastna'] ?? null) ? VlastnaStranka::hodnoty($s['vlastna'], $weby) : []), $weby) . $vlozene,
            'weby' => $webyJson,
            'skripty' => $skripty,
        ];
        $html = Sablona::dopln($ram, $hodnoty, $weby);
        $jazyk = $en ? 'en' : 'sk';
        if ($en) {
            // Anglická stránka (len PHP generátor, krok 7): jazyk dokumentu a og:locale
            $html = strtr($html, ['<html lang="sk"' => '<html lang="en"', 'content="sk_SK"' => 'content="en_US"']);
        }
        // Krok 8: názov a text výzvy z DB (len keď je aktívna; bez nej sa nič nemení)
        $vyzva = $this->vyzva();
        if ($vyzva !== null) {
            $html = Vyzva::dopln($html, $vyzva);
        }
        // Krok 11: menu a pätička z nastavení, prepínač jazyka (len tam, kde je EN verzia). Bez nastavení a bez EN sa
        // nič nemení, takže výstup ostáva bajtovo ako zo zostav.py.
        $nastavenia = $this->nastavenia();
        $menu = Vzhlad::menuZDat($nastavenia['menu'][$web] ?? null);
        $vlastne = $menu === null ? [] : $this->vlastneMenu();
        if ($menu !== null) {
            // položka na vlastnú stránku, ktorá nie je zverejnená (skrytá, zmazaná), z menu vypadne
            $menu = array_values(array_filter($menu, static fn (array $p): bool => !Vzhlad::jeVlastna($p['stranka']) || isset($vlastne[$p['stranka']])));
            $menu = $menu === [] ? null : $menu;
        }
        $prepinac = (string) ($s['prepinac'] ?? '');
        if ($menu !== null || $en || $prepinac !== '') {
            $html = Vzhlad::nav($html, $menu ?? ($en ? Vzhlad::predvoleneMenu() : null), $jazyk, $weby, $prepinac, $vlastne);
        }
        $patika = Vzhlad::patikaZDat($nastavenia['patika'] ?? null);
        if ($patika !== null) {
            $html = Vzhlad::patika($html, $patika, $jazyk, $weby);
        } elseif ($en) {
            $html = strtr($html, [Vzhlad::PATIKA_TEXT_SK => Vzhlad::PATIKA_TEXT_EN]);
        }
        return $html;
    }

    /**
     * Menu, pätička a poradie sekcií z „Vzhľadu webu“ (`nastavenia.json` v dátach; [] ak ich niet).
     * @return array<string, mixed>
     */
    public function nastavenia(): array
    {
        if ($this->nastavenia === null) {
            $cesta = $this->zdrojDat . '/' . Typy::NASTAVENIA;
            $data = is_file($cesta) ? Py::citajJson($cesta) : [];
            $this->nastavenia = is_array($data) ? $data : [];
        }
        return $this->nastavenia;
    }

    /**
     * Vlastné stránky z blokov ako cieľ položky menu: [vlastna:<id> => [web, "<slug>/", názov, názov]].
     * @return array<string, array{0:string, 1:string, 2:string, 3:string}>
     */
    public function vlastneMenu(): array
    {
        if ($this->vlastneMenu === null) {
            $this->vlastneMenu = [];
            foreach (VlastnaStranka::zDat($this->zdrojDat, $this->stranky()) as $web => $zoznam) {
                foreach ($zoznam as $v) {
                    if (is_int($v['id'] ?? null)) {
                        $nazov = is_string($v['nazov'] ?? null) && $v['nazov'] !== '' ? $v['nazov'] : (string) $v['slug'];
                        $this->vlastneMenu['vlastna:' . $v['id']] = [(string) $web, $v['slug'] . '/', $nazov, $nazov];
                    }
                }
            }
        }
        return $this->vlastneMenu;
    }

    /**
     * Prepisy textov stránok z administrácie (`texty.json` v dátach: {web: {vystup: {pole: hodnota}}}; [] ak ich niet).
     * @return array<string, mixed>
     */
    public function texty(): array
    {
        if ($this->texty === null) {
            $cesta = $this->zdrojDat . '/' . Typy::TEXTY;
            $data = is_file($cesta) ? Py::citajJson($cesta) : [];
            $this->texty = is_array($data) ? $data : [];
        }
        return $this->texty;
    }

    /** Definícia polí stránok (`stranky/polia.json`). @return array<string, mixed> */
    public function polia(): array
    {
        $data = Py::citajJson($this->zdroj . '/stranky/polia.json');
        return is_array($data) ? $data : [];
    }

    /**
     * Názov a text aktívnej výzvy z `vyzva.json` v dátach (null = súbor nie je, výzva nie je aktívna).
     * @return array{nazov:string, text:string}|null
     */
    public function vyzva(): ?array
    {
        $cesta = $this->zdrojDat . '/' . Typy::VYZVA;
        if (!is_file($cesta)) {
            return null;
        }
        $data = Py::citajJson($cesta);
        if (!is_array($data) || !is_string($data['nazov'] ?? null) || !is_string($data['text'] ?? null)) {
            return null;
        }
        return ['nazov' => $data['nazov'], 'text' => $data['text']];
    }

    /**
     * Anglické texty pretekov z `preteky.en.json` v dátach ([] ak ich niet). Zoznam {slug, …anglické polia}.
     * @return list<array<string, mixed>>
     */
    public function enPreteky(): array
    {
        $cesta = $this->zdrojDat . '/' . Typy::EN_PRETEKY;
        if (!is_file($cesta)) {
            return [];
        }
        $en = Py::citajJson($cesta);
        return is_array($en) ? array_values(array_filter($en, 'is_array')) : [];
    }

    /**
     * Stránka webu $web má anglickú verziu, keď je v dátach aspoň jeden anglický text: EN texty preteku s rovnakým
     * slugom ako kľúč webu alebo anglický názov položky v menu toho webu (Vzhľad webu). Chýbajúce EN texty nahradí
     * slovenský text (pretek) alebo základný anglický názov (menu). Bez EN textov sa nič nemení (zhoda so zostav.py).
     */
    public function maEn(string $web): bool
    {
        foreach ($this->enPreteky() as $e) {
            if (($e['slug'] ?? null) === $web) {
                return true;
            }
        }
        foreach (Vzhlad::menuZDat($this->nastavenia()['menu'][$web] ?? null) ?? [] as $p) {
            if (trim($p['en']) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * `<script type="application/json" id="data-<meno>">` so zlúčenými SK + EN dátami; obsah.js ho použije namiesto
     * načítania data/<meno>.json. Znaky < > & sa v JSON zapíšu ako \uXXXX, takže sa nedá ukončiť značka script.
     */
    private function vlozeneData(string $meno): string
    {
        if (!preg_match('/^[a-z]+$/D', $meno)) {
            throw new RuntimeException("Neplatné meno dát {$meno}");
        }
        $data = Py::citajJson($this->zdrojDat . '/' . $meno . '.json');
        if ($meno === 'preteky' && is_array($data)) {
            $data = Preklad::zlucPreteky($data, $this->enPreteky());
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
            | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        return "<script type=\"application/json\" id=\"data-{$meno}\">{$json}</script>\n";
    }

    /**
     * Zostaví všetky weby do $ciel/<priecinok>/ (existujúci priečinok webu zmaže). Vráti [kľúč webu => priečinok].
     * @return array<string, string>
     */
    public function zostav(string $ciel, bool $nahlad = false, ?array $weby = null): array
    {
        $stranky = $this->stranky();
        $weby ??= $this->weby();
        if ($nahlad) {
            $weby = self::adresyNahladu($weby, $stranky);
        }
        // preteky pridané v administrácii: web v podpriečinku klubu, adresa = adresa klubu + <slug>/ (ako zostav.py)
        $vsetky = [];
        foreach ($stranky as $web => $conf) {
            if (!str_starts_with((string) $web, '_')) {
                $vsetky[] = [(string) $web, $conf];
            }
        }
        $enTexty = [];
        foreach ($this->enPreteky() as $e) {
            $enTexty[(string) ($e['slug'] ?? '')] = $e;
        }
        foreach ($this->novePreteky($stranky) as [$slug, $pretek]) {
            $weby[$slug] = ['adresa' => (string) self::povinne(self::povinne($weby, 'klub'), 'adresa') . $slug . '/'];
            $vsetky[] = [$slug, NovyPretek::web($stranky, $slug, $pretek, $enTexty[$slug] ?? null)];
        }
        // vlastné stránky z blokov (úprava 8): na svojom webe v <slug>/index.html (ako zostav.py)
        $definicie = $stranky;
        $vlastne = VlastnaStranka::zDat($this->zdrojDat, $definicie);
        $ram = Py::citajText($this->zdroj . '/spolocne/ram.html');
        $hotove = [];
        foreach ($vsetky as [$web, $conf]) {
            if (!array_key_exists($web, $weby)) {
                throw new RuntimeException("web {$web} nie je vo weby.json");
            }
            $von = Subory::cesta($ciel, (string) self::povinne($conf, 'priecinok'));
            if (!empty($conf['vnoreny']) && file_exists($von)) {
                throw new RuntimeException("pretek {$web}: priečinok {$conf['priecinok']} už obsadil web klubu");
            }
            Subory::zmaz($von);
            Subory::kopiruj($this->zdroj . '/spolocne', $von . '/spolocne', ['ram.html']);
            Subory::kopiruj($this->zdrojDat, $von . '/data', ['README.md', Typy::EN_PRETEKY, Typy::NASTAVENIA, Typy::VYZVA, Typy::TEXTY, Typy::VLASTNE]);
            foreach ($conf['subory'] ?? [] as $p) {
                Subory::kopiruj(Subory::cesta($this->zdroj, $p), Subory::cesta($von, $p));
            }
            $stranky = self::povinne($conf, 'stranky');
            foreach (empty($conf['vnoreny']) ? ($vlastne[$web] ?? []) : [] as $v) {
                $stranky[] = VlastnaStranka::stranka($definicie, $v);
            }
            if (isset($conf['en']) && $this->maEn($web)) {
                $stranky[] = ['jazyk' => 'en', 'prepinac' => 'sk'] + $conf['en']; // len PHP generátor; zostav.py kľúč `en` ignoruje
                foreach ($stranky as $i => $s) {
                    if (($s['vystup'] ?? '') === 'index.html') {
                        $stranky[$i]['prepinac'] = 'en'; // slovenská úvodná stránka odkazuje na /en/
                        break;
                    }
                }
            }
            foreach ($stranky as $s) {
                foreach ($s['css'] ?? [] as $c) {
                    $css = Py::citajText($this->zdroj . '/stranky/' . $c);
                    if (Py::pravda($s['rozsah'] ?? null)) {
                        $css = Css::predpona($css, (string) $s['rozsah']) . "\n";
                    }
                    Subory::zapis(Subory::cesta($von, 'stranky/' . $c), $css);
                }
                foreach ($s['js'] ?? [] as $j) {
                    Subory::zapis(Subory::cesta($von, 'stranky/' . $j), Py::citajText($this->zdroj . '/stranky/' . $j));
                }
                Subory::zapis(
                    Subory::cesta($von, (string) self::povinne($s, 'vystup')),
                    $this->stranka($ram, $web, $s, $weby, $conf['obrazok'] ?? '')
                );
                if (Py::pravda($s['chyba'] ?? null)) {
                    // Apache (Websupport) vráti pri neexistujúcej adrese túto stránku; Netlify berie 404.html sám
                    Subory::zapis($von . '/.htaccess', "ErrorDocument 404 /{$s['vystup']}\n");
                }
            }
            if (empty($conf['vnoreny'])) {
                $hotove[$web] = $von; // nový pretek je v priečinku klubu, s ním sa aj vymení a spojí
            }
        }
        return $hotove;
    }

    /**
     * Preteky z `preteky.json` v dátach, ktoré nie sú webom v stranky.json (NovyPretek::nove).
     * @param array<string, mixed>|null $stranky
     * @return list<array{0:string, 1:array<string, mixed>}>
     */
    public function novePreteky(?array $stranky = null): array
    {
        $cesta = $this->zdrojDat . '/preteky.json';
        return NovyPretek::nove($stranky ?? $this->stranky(), is_file($cesta) ? Py::citajJson($cesta) : []);
    }

    /**
     * Konfigurácia webu podľa kľúča: web zo stranky.json alebo pretek pridaný v administrácii (šablóna `_pretek`,
     * priečinok v priečinku klubu). null = taký web nie je (alebo neplatný slug).
     * @return array<string, mixed>|null
     */
    public function konfiguraciaWebu(string $web): ?array
    {
        $stranky = $this->stranky();
        if (!str_starts_with($web, '_') && is_array($stranky[$web] ?? null)) {
            return $stranky[$web];
        }
        if (!NovyPretek::jeSlug($web) || !isset($stranky['klub'], $stranky[NovyPretek::SABLONA])) {
            return null;
        }
        return NovyPretek::web($stranky, $web, ['nazov' => $web]);
    }

    /**
     * Weby na rovnakej doméne poskladá do $ciel/<doména>/ podľa ciest v adresách (spoj() v Pythone).
     * @param array<string, string> $hotove
     * @return array<string, string> [doména => priečinok]
     */
    public static function spoj(array $hotove, array $weby, string $ciel): array
    {
        $domeny = [];
        foreach ($hotove as $web => $priecinok) {
            $adresa = Py::urlsplit((string) self::povinne(self::povinne($weby, (string) $web), 'adresa'));
            $domeny[$adresa['netloc']][] = [trim($adresa['path'], '/'), $priecinok];
        }
        $von = [];
        foreach ($domeny as $domena => $casti) {
            $domena = (string) $domena;
            $spolu = rtrim($ciel, '\\/') . '/' . str_replace(':', '_', $domena);
            Subory::zmaz($spolu);
            // najprv koreň, potom hlbšie cesty (usort je stabilný); zhodný súbor z dvoch webov je chyba
            $hlbka = static fn (string $c): int => substr_count($c, '/') + ($c !== '' ? 1 : 0);
            usort($casti, static fn (array $a, array $b): int => $hlbka($a[0]) <=> $hlbka($b[0]));
            foreach ($casti as [$cesta, $priecinok]) {
                $kam = Subory::cesta($spolu, $cesta);
                if ($cesta !== '' && is_dir($kam) && !Subory::jePrazdny($kam)) {
                    throw new RuntimeException("{$domena}/{$cesta} už obsadil iný web");
                }
                Subory::kopiruj($priecinok, $kam, [], true);
            }
            $von[$domena] = $spolu;
        }
        return $von;
    }

    /**
     * Zostaví weby (ako `zostav.py [--nahlad] [--spoj]`) do dočasného priečinka v $ciel a potom každý hotový
     * priečinok vymení premenovaním: starý -> .stary-*, nový -> miesto starého, starý sa zmaže. Pri chybe pred
     * výmenou ostane $ciel nezmenený. Vráti [kľúč webu alebo doména => priečinok].
     * Pri $spoj berie domény z adries bez náhľadu (rovnako ako zostav.py --nahlad --spoj).
     * $navyse: súbory pridané do hotového webu pred výmenou (médiá z knižnice, krok 6), [kľúč webu => [cesta => zdroj]].
     * @param array<string, array<string, string>> $navyse
     * @return array<string, string>
     */
    public function zverejni(string $ciel, bool $nahlad = false, ?array $weby = null, bool $spoj = false, array $navyse = []): array
    {
        Subory::priecinok($ciel);
        $ciel = rtrim($ciel, '\\/');
        $id = bin2hex(random_bytes(4));
        $docasny = "{$ciel}/.generuje-{$id}";
        try {
            if ($spoj) {
                $hotove = $this->zostav("{$docasny}/_weby", $nahlad, $weby);
                $nove = self::spoj($hotove, $weby ?? $this->weby(), $docasny);
                Subory::zmaz("{$docasny}/_weby");
            } else {
                $nove = $this->zostav($docasny, $nahlad, $weby);
            }
            foreach ($navyse as $kluc => $subory) {
                if (isset($nove[$kluc])) {
                    self::pridajSubory($nove[$kluc], $subory);
                }
            }
        } catch (Throwable $e) {
            Subory::zmaz($docasny);
            throw $e;
        }
        $vysledok = [];
        $stare = [];
        try {
            foreach ($nove as $kluc => $priecinok) {
                $nazov = basename($priecinok);
                $finalny = "{$ciel}/{$nazov}";
                if (file_exists($finalny)) {
                    $stary = "{$ciel}/.stary-{$id}-{$nazov}";
                    if (!rename($finalny, $stary)) {
                        throw new RuntimeException("Premenovanie {$finalny} zlyhalo");
                    }
                    $stare[$finalny] = $stary;
                }
                if (!rename($priecinok, $finalny)) {
                    throw new RuntimeException("Premenovanie {$priecinok} na {$finalny} zlyhalo");
                }
                $vysledok[$kluc] = $finalny;
            }
        } catch (Throwable $e) {
            // vrátiť, čo sa už vymenilo: nové preč, staré späť
            foreach ($vysledok as $finalny) {
                Subory::zmaz($finalny);
            }
            foreach ($stare as $finalny => $stary) {
                @rename($stary, $finalny);
            }
            Subory::zmaz($docasny);
            throw $e;
        }
        foreach ($stare as $stary) {
            Subory::zmaz($stary);
        }
        Subory::zmaz($docasny);
        return $vysledok;
    }

    /**
     * Skopíruje súbory do hotového webu. Cesta = relatívna, len bezpečné časti (bez .., skrytých súborov);
     * existujúci súbor webu sa neprepíše (médiá nesmú nahradiť šablónu ani dáta).
     * @param array<string, string> $subory [cesta vo webe => zdrojový súbor]
     */
    public static function pridajSubory(string $web, array $subory): void
    {
        foreach ($subory as $cesta => $zdroj) {
            $cesta = (string) $cesta;
            foreach (explode('/', $cesta) as $cast) {
                if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]*$/D', $cast)) {
                    throw new RuntimeException("Neplatná cesta súboru {$cesta}");
                }
            }
            $kam = $web . '/' . $cesta;
            if (file_exists($kam)) {
                throw new RuntimeException("Súbor {$cesta} vo webe už existuje");
            }
            Subory::priecinok(dirname($kam));
            if (!is_file($zdroj) || !copy($zdroj, $kam)) {
                throw new RuntimeException("Kopírovanie {$zdroj} zlyhalo");
            }
        }
    }

    private static function povinne(mixed $pole, string $kluc): mixed
    {
        if (!is_array($pole) || !array_key_exists($kluc, $pole)) {
            throw new RuntimeException("chýba kľúč {$kluc}");
        }
        return $pole[$kluc];
    }
}

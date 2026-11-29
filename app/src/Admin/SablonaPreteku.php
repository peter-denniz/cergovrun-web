<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Obsah\Pretek;

/**
 * HTML obrazoviek Pretekov (krok 7): zoznam a editor jedného preteku. Pravidlá ako v ostatných šablónach:
 * každá hodnota ide cez Sablony::e(), každý POST formulár má CSRF, adresy sa skladajú z $cesta a pevného ?a=<akcia>.
 * Pri preteku s anglickou verziou má každé pole a každý riadok zoznamu vedľa slovenského textu aj anglický (_en);
 * prázdny anglický text = na EN stránke sa použije slovenský.
 */
final class SablonaPreteku
{
    public const STAV = ['koncept' => 'Koncept', 'zverejnene' => 'Zverejnené'];

    /** Zoznamy: názov => [nadpis, [pole => popis]]. Poradie polí je poradie vo formulári. */
    private const ZOZNAMY = [
        'cisla' => ['Veľké čísla v detaile preteku', ['hodnota' => 'Hodnota', 'popis' => 'Popis']],
        'obcerstvovacky' => ['Občerstvovačky (na mape a profile)', ['km_trasy' => 'Km trasy', 'nazov' => 'Miesto', 'popis' => 'Popis']],
        'propozicie' => ['Propozície', ['nazov' => 'Názov', 'hodnota' => 'Hodnota']],
        'harmonogram' => ['Harmonogram', ['cas' => 'Čas', 'popis' => 'Popis']],
        'doprava' => ['Doprava', ['nazov' => 'Názov', 'hodnota' => 'Hodnota']],
        'organizatori' => ['Organizátori a partneri', ['nazov' => 'Názov', 'rola' => 'Rola']],
    ];

    private const ARCHIV = ['rocnik' => 'Ročník', 'datum' => 'Dátum', 'v_cieli' => 'V cieli', 'vitaz_meno' => 'Víťaz', 'vitaz_cas' => 'Čas víťaza',
        'vitazka_meno' => 'Víťazka', 'vitazka_cas' => 'Čas víťazky', 'vysledky' => 'Adresa výsledkov'];

    private const TEXTY = [
        'nazov' => 'Názov', 'podnadpis' => 'Riadok nad názvom', 'popis' => 'Krátky popis', 'stav' => 'Stav ročníka',
        'mesiac' => 'Mesiac (karta na úvode klubu)', 'miesto' => 'Miesto (karta na úvode klubu)', 'liga' => 'Liga (prázdne = žiadna)',
        'start' => 'Štart (popis na mape)', 'ciel' => 'Cieľ (popis na mape, prázdne = ako štart)',
    ];

    /**
     * @param array<string, mixed> $m model z Pretek::doFormulara / Pretek::model
     * @param array<string, string> $chyby kľúč (napr. cisla.0.popis) => text chyby
     * @param array{id:int, kluc:string, stav:string, verzia:int, ma_koncept:bool} $pretek
     * @param array<string, string> $gpx [cesta v knižnici => popis] GPX súbory knižnice
     * @param list<array{0:string, 1:string}> $nahlady odkazy na náhľad [text, adresa]
     * @param list<string> $trasy kľúče trás z trate.json (prázdne = výber trasy sa nezobrazí)
     * @param bool $pridany pretek pridaný v administrácii (dá sa skryť a zmazať), $adresa = jeho adresa na webe
     */
    public static function formular(string $cesta, string $csrf, array $m, array $chyby, array $pretek, bool $en, array $gpx, array $nahlady,
        array $trasy = [], bool $pridany = false, bool $smieZmazat = false, string $adresa = '', bool $smieHistoriu = false): string
    {
        $html = '';
        foreach ($nahlady as [$text, $url]) {
            $html .= '<p class="sprava" role="status">Náhľad je pripravený: <a href="' . Sablony::e($url) . '" target="_blank" rel="noopener">'
                . Sablony::e($text) . '</a> (nič sa nezverejnilo).</p>';
        }
        $znacka = '<span class="stav ' . Sablony::e($pretek['stav']) . '">' . Sablony::e(self::STAV[$pretek['stav']] ?? $pretek['stav']) . '</span>';
        if ($pretek['ma_koncept']) {
            $znacka .= ' <span class="stav zmeny">neuverejnené zmeny (na webe je staršia verzia)</span>';
        }
        $html .= '<p class="info">Stav: ' . $znacka . ' · web: <code>' . Sablony::e($pretek['kluc']) . '</code>'
            . ($en ? ' · anglická verzia: prázdne anglické pole zobrazí slovenský text' : '') . '</p>'
            . ($en ? '<p class="male">Anglickú stránku (adresa <code>en/</code>, odkaz EN v hlavičke webu) zapne už jedno vyplnené anglické pole'
                . ' po zverejnení preteku, alebo anglický názov v menu tohto webu (Vzhľad webu). Bez anglických textov web EN nemá.</p>' : '');
        if ($chyby !== []) {
            $html .= Sablony::sprava('Pretek sa neuložil, opravte označené polia (' . count($chyby) . ').', true);
        }

        $html .= '<form class="editor" id="f-editor" method="post" action="' . Sablony::e($cesta) . '?a=pretek_uloz">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="id" value="' . (int) $pretek['id'] . '">'
            . '<input type="hidden" name="verzia" value="' . (int) $pretek['verzia'] . '">';

        $html .= '<fieldset><legend>Základ</legend>';
        foreach (self::TEXTY as $k => $popis) {
            $html .= self::pole($k, $popis, $m['sk'][$k] ?? '', $en && in_array($k, Pretek::EN_TEXTY, true) ? ($m['en'][$k] ?? '') : null, $chyby,
                $k === 'popis' || $k === 'stav' ? 'textarea' : 'text', $k === 'nazov');
        }
        $html .= self::pole('datum', 'Dátum posledného ročníka', $m['sk']['datum'] ?? '', null, $chyby, 'date', true);
        $html .= self::pole('itra', 'ITRA body (prázdne = žiadne)', $m['sk']['itra'] ?? '', null, $chyby, 'text');
        $html .= self::pole('registracia', 'Registrácia (adresa)', $m['sk']['registracia'] ?? '', null, $chyby, 'url');
        $aktGpx = (string) ($m['sk']['gpx'] ?? '');
        $moznosti = '<option value="">— vlastná adresa (pole nižšie) —</option>';
        foreach ($gpx as $c => $popis) {
            $moznosti .= '<option value="' . Sablony::e($c) . '"' . ($c === $aktGpx ? ' selected' : '') . '>'
                . Sablony::e($popis) . ' (' . Sablony::e($c) . ')</option>';
        }
        $html .= '<div class="pole"><label for="f-gpx_subor">GPX trate: súbor z knižnice</label>'
            . '<select id="f-gpx_subor" name="gpx_subor">' . $moznosti . '</select></div>';
        $html .= self::pole('gpx', 'alebo adresa GPX (použije sa, keď nie je vybraný súbor)', $aktGpx, null, $chyby, 'text');
        $html .= '<p class="male">GPX nahráte v časti <a href="' . Sablony::e($cesta) . '?a=subory">Súbory</a>, potom ho vyberte zo zoznamu.'
            . ' Pri uložení sa z vybraného súboru vytvorí trať na mape a profil (vlastná trať tohto preteku, zverejní sa spolu s ním);'
            . ' trasa nižšie sa vtedy nepoužije. Adresa http(s) sa nesťahuje a trať sa nemení.</p>';
        if ($trasy !== []) {
            $html .= self::vyberTrasy($trasy, $m['sk']['trasa'] ?? '', $chyby);
        }
        $html .= '</fieldset>';
        $html .= self::karta($m['karta'] ?? null, $chyby);

        foreach (self::ZOZNAMY as $zoznam => [$nadpis, $polia]) {
            $html .= self::zoznam($zoznam, $nadpis, $polia, $m['zoznamy'][$zoznam] ?? [], $en, $chyby);
        }

        $html .= '<fieldset><legend>Traťové rekordy</legend>';
        foreach (['muzi' => 'Muži', 'zeny' => 'Ženy'] as $kto => $nazov) {
            $html .= '<div class="riadok"><strong>' . Sablony::e($nazov) . '</strong>';
            foreach (['cas' => 'Čas', 'meno' => 'Meno', 'klub' => 'Klub', 'rok' => 'Rok'] as $p => $popis) {
                $html .= self::vstup("rekordy[{$kto}][{$p}]", "rekordy.{$kto}.{$p}", $popis, $m['rekordy'][$kto][$p] ?? '', $chyby);
            }
            $html .= '</div>';
        }
        $html .= '</fieldset>';

        $html .= '<fieldset><legend>Archív ročníkov</legend><div class="zoznam-riadkov" data-zoznam="archiv">';
        $riadky = $m['archiv'] ?? [];
        $pocet = count($riadky) + 2;
        for ($i = 0; $i < $pocet; $i++) {
            $html .= '<div class="riadok">';
            foreach (self::ARCHIV as $p => $popis) {
                $html .= self::vstup("archiv[{$i}][{$p}]", "archiv.{$i}.{$p}", $popis, $riadky[$i][$p] ?? '', $chyby);
            }
            $html .= '</div>';
        }
        $html .= '</div><button type="button" class="pridat" data-pridat="archiv" hidden>+ Pridať riadok</button></fieldset>';

        $html .= '<p class="male">Prázdny riadok sa pri uložení zahodí. Riadok zmažete vymazaním jeho polí. Poradie je poradie na webe.'
            . ' Fotky, logo a body na mape sa tu neupravujú; novú trať na mape vytvoríte výberom GPX z knižnice.</p>';
        $html .= '</form>';
        $lista = (new Lista('Pretek ' . $pretek['kluc'], ['f-editor']))->kroky('f-editor')->stav($znacka)->neulozene($chyby !== []);
        foreach ($nahlady as [$text, $url]) {
            $lista->odkaz('Náhľad: ' . $text, $url, true);
        }

        $id = '<input type="hidden" name="id" value="' . (int) $pretek['id'] . '">';
        if ($pretek['ma_koncept']) {
            $lista->dalsie('<form method="post" action="' . Sablony::e($cesta) . '?a=pretek_zahodit">' . Sablony::csrf($csrf)
                . $id . '<button type="submit">Zahodiť neuverejnené zmeny</button></form>');
        }
        if ($pridany) {
            $html .= '<h2>Pretek na webe</h2><p class="male">Tento pretek bol pridaný v administrácii. Na webe je v podpriečinku klubu'
                . ($adresa !== '' ? ': <a href="' . Sablony::e($adresa) . '" target="_blank" rel="noopener">' . Sablony::e($adresa) . '</a>' : '')
                . '. Kým je koncept, na webe nie je (ani na úvode klubu).</p>';
            if ($pretek['stav'] === 'zverejnene') {
                $lista->dalsie('<form method="post" action="' . Sablony::e($cesta) . '?a=pretek_stiahnut">' . Sablony::csrf($csrf)
                    . $id . '<button type="submit">Skryť z webu (späť na koncept)</button></form>');
            }
            if ($smieZmazat) {
                $lista->dalsie('<form method="post" action="' . Sablony::e($cesta) . '?a=pretek_zmazat">' . Sablony::csrf($csrf) . $id
                    . '<label class="male"><input type="checkbox" name="potvrdit" value="1" required> Naozaj zmazať tento pretek'
                    . ' (zmizne z webu aj zo zoznamu; dá sa vrátiť v Histórii)</label> <button type="submit" class="nebezpecne">Zmazať pretek</button></form>');
            }
            $lista->odkaz('Pretek na webe', $pretek['stav'] === 'zverejnene' ? $adresa : '', true);
        }
        if ($smieHistoriu) {
            $lista->odkaz('História zmien preteku', $cesta . '?a=historia&polozka=' . (int) $pretek['id']);
        }
        $lista->odkaz('← Späť na preteky', $cesta . '?a=preteky');
        return $lista->obal($html . '<p><a href="' . Sablony::e($cesta) . '?a=preteky">← Späť na preteky</a></p>');
    }

    /**
     * Formulár nového preteku: názov, adresa (slug), obsah (kópia existujúceho preteku alebo prázdna šablóna), trasa.
     * @param array<string, string> $hodnoty nazov, slug, zdroj, trasa
     * @param array<string, string> $chyby
     * @param array<int, string> $zdroje [id preteku => názov]
     * @param list<string> $trasy
     */
    public static function novy(string $cesta, string $csrf, array $hodnoty, array $chyby, array $zdroje, array $trasy, string $adresaKlubu): string
    {
        $e = Sablony::e(...);
        $h = $chyby !== [] ? Sablony::sprava('Pretek sa nevytvoril, opravte označené polia.', true) : '';
        $h .= '<p class="info">Nový pretek vznikne ako <strong>koncept</strong>: na webe nebude, kým ho v editore nezverejníte. Web preteku bude na adrese '
            . '<code>' . $e($adresaKlubu) . '&lt;adresa&gt;/</code> (podpriečinok klubového webu, nie subdoména).</p>';
        $h .= '<form class="editor" method="post" action="' . $e($cesta) . '?a=pretek_vytvor">' . Sablony::csrf($csrf) . '<fieldset><legend>Nový pretek</legend>';
        $pole = static function (string $k, string $popis, string $vstup) use ($chyby, $e): string {
            return '<div class="pole' . (isset($chyby[$k]) ? ' ma-chybu' : '') . '"><label for="f-' . $k . '">' . $e($popis) . '</label>' . $vstup
                . (isset($chyby[$k]) ? '<p class="chyba-pola" role="alert">' . $e($chyby[$k]) . '</p>' : '') . '</div>';
        };
        $h .= $pole('nazov', 'Názov preteku', '<input id="f-nazov" type="text" name="nazov" maxlength="160" required value="' . $e($hodnoty['nazov'] ?? '') . '">');
        $h .= $pole('slug', 'Adresa na webe (prázdne = z názvu bez diakritiky)', '<input id="f-slug" type="text" name="slug" maxlength="40" pattern="[a-z0-9]+(-[a-z0-9]+)*"'
            . ' value="' . $e($hodnoty['slug'] ?? '') . '"><span class="male">2 až 40 znakov: malé písmená, číslice a pomlčky, napr. jarny-beh-cergova</span>');
        $moznosti = '<option value="prazdny"' . (($hodnoty['zdroj'] ?? 'prazdny') === 'prazdny' ? ' selected' : '') . '>Prázdna šablóna (texty na doplnenie)</option>';
        foreach ($zdroje as $id => $nazov) {
            $moznosti .= '<option value="' . (int) $id . '"' . (($hodnoty['zdroj'] ?? '') === (string) $id ? ' selected' : '') . '>Kópia preteku: ' . $e($nazov) . '</option>';
        }
        $h .= $pole('zdroj', 'Obsah na začiatok', '<select id="f-zdroj" name="zdroj">' . $moznosti . '</select>');
        $h .= self::vyberTrasy($trasy, $hodnoty['trasa'] ?? '', $chyby, 'ako kopírovaný pretek (pri prázdnej šablóne prvá)');
        $h .= '</fieldset><div class="tlacidla"><button class="hlavne" type="submit">Vytvoriť koncept</button></div></form>';
        return $h . '<p><a href="' . $e($cesta) . '?a=preteky">← Späť na preteky</a></p>';
    }

    /**
     * @param list<string> $trasy
     * @param array<string, string> $chyby
     */
    private static function vyberTrasy(array $trasy, string $vybrana, array $chyby, string $prazdna = ''): string
    {
        $moznosti = $prazdna !== '' ? '<option value="">' . Sablony::e($prazdna) . '</option>' : '';
        foreach ($trasy as $t) {
            $moznosti .= '<option value="' . Sablony::e($t) . '"' . ($t === $vybrana ? ' selected' : '') . '>' . Sablony::e($t) . '</option>';
        }
        return '<div class="pole' . (isset($chyby['trasa']) ? ' ma-chybu' : '') . '"><label for="f-trasa">Trasa na mape a profile (trate.json)</label>'
            . '<select id="f-trasa" name="trasa">' . $moznosti . '</select>'
            . (isset($chyby['trasa']) ? '<p class="chyba-pola" role="alert">' . Sablony::e($chyby['trasa']) . '</p>' : '') . '</div>';
    }

    /**
     * Karta preteku na úvode klubu (čísla, zvýraznenie, výsledky).
     * @param array<string, mixed>|null $k model karty
     * @param array<string, string> $chyby
     */
    private static function karta(?array $k, array $chyby): string
    {
        $k ??= ['cisla' => [], 'zvyraznenie' => [], 'rok' => '', 'url' => ''];
        $h = '<fieldset><legend>Karta na úvode klubu</legend><div class="zoznam-riadkov">';
        for ($i = 0; $i < Pretek::KARTA_CISLA; $i++) {
            $h .= '<div class="riadok">' . self::vstup("karta[cisla][{$i}][hodnota]", "karta.cisla.{$i}.hodnota", 'Číslo', $k['cisla'][$i]['hodnota'] ?? '', $chyby)
                . self::vstup("karta[cisla][{$i}][popis]", "karta.cisla.{$i}.popis", 'Popis', $k['cisla'][$i]['popis'] ?? '', $chyby) . '</div>';
        }
        $h .= '</div><div class="riadok"><strong>Zvýraznenie</strong>';
        foreach (['nadpis' => 'Nadpis (napr. Traťový rekord)', 'meno' => 'Meno', 'doplnok' => 'Doplnok (rok, klub)', 'cas' => 'Čas', 'tempo' => 'Tempo'] as $p => $popis) {
            $h .= self::vstup("karta[zvyraznenie][{$p}]", "karta.zvyraznenie.{$p}", $popis, $k['zvyraznenie'][$p] ?? '', $chyby);
        }
        $h .= '</div><div class="riadok"><strong>Výsledky</strong>' . self::vstup('karta[rok]', 'karta.rok', 'Rok', $k['rok'], $chyby)
            . self::vstup('karta[url]', 'karta.url', 'Adresa výsledkov', $k['url'], $chyby) . '</div>';
        return $h . '<p class="male">Karta je na úvode klubu v zozname pretekov (tlačidlá Detail preteku, Výsledky, GPX).</p></fieldset>';
    }

    /**
     * @param list<array{id:int, kluc:string, stav:string, ma_koncept:bool, nazov:string, datum:string, upravene:string, upravil:string}> $zoznam
     */
    public static function zoznamPretekov(string $cesta, array $zoznam): string
    {
        if ($zoznam === []) {
            return '<p class="prazdne">V databáze nie sú preteky (najprv treba importovať data/*.json).</p>';
        }
        $riadky = '';
        foreach ($zoznam as $p) {
            $znacka = '<span class="stav ' . Sablony::e($p['stav']) . '">' . Sablony::e(self::STAV[$p['stav']] ?? $p['stav']) . '</span>'
                . ($p['ma_koncept'] ? ' <span class="stav zmeny">neuverejnené zmeny</span>' : '');
            $riadky .= '<tr><td><a href="' . Sablony::e($cesta) . '?a=pretek&amp;id=' . (int) $p['id'] . '">'
                . Sablony::e($p['nazov'] !== '' ? $p['nazov'] : $p['kluc']) . '</a></td>'
                . '<td>' . Sablony::e(SablonyNovinky::datum($p['datum'])) . '</td><td>' . $znacka . '</td>'
                . '<td class="male">' . Sablony::e(SablonyNovinky::datum(substr($p['upravene'], 0, 10))) . ($p['upravil'] !== '' ? ' · ' . Sablony::e($p['upravil']) : '') . '</td></tr>';
        }
        return '<table class="zoznam"><thead><tr><th>Pretek</th><th>Posledný ročník</th><th>Stav</th><th>Upravené</th></tr></thead><tbody>'
            . $riadky . '</tbody></table>';
    }

    /**
     * Jedno pole formulára: slovenský vstup a (pri preteku s EN verziou) anglický vstup vedľa neho.
     * @param array<string, string> $chyby
     */
    private static function pole(string $k, string $popis, string $sk, ?string $en, array $chyby, string $druh, bool $povinne = false, ?string $zoznam = null): string
    {
        $vstup = static function (string $meno, string $hodnota, bool $enPole) use ($druh, $povinne, $zoznam): string {
            $id = 'f-' . $meno;
            if ($druh === 'textarea') {
                return '<textarea id="' . Sablony::e($id) . '" name="' . Sablony::e($meno) . '" rows="3">' . Sablony::e($hodnota) . '</textarea>';
            }
            return '<input id="' . Sablony::e($id) . '" type="' . ($druh === 'date' ? 'date' : ($druh === 'url' ? 'url' : 'text')) . '" name="' . Sablony::e($meno)
                . '" value="' . Sablony::e($hodnota) . '"' . ($povinne && !$enPole ? ' required' : '')
                . ($zoznam !== null && !$enPole ? ' list="' . Sablony::e($zoznam) . '"' : '') . '>';
        };
        $h = '<div class="pole' . (isset($chyby[$k]) || isset($chyby[$k . '_en']) ? ' ma-chybu' : '') . '"><label for="f-' . Sablony::e($k) . '">' . Sablony::e($popis) . '</label>';
        $h .= $en === null ? $vstup($k, $sk, false) : '<div class="dvojica"><div>' . $vstup($k, $sk, false) . '<span class="male">SK</span></div><div>'
            . $vstup($k . '_en', $en, true) . '<span class="male">EN</span></div></div>';
        foreach ([$k, $k . '_en'] as $c) {
            if (isset($chyby[$c])) {
                $h .= '<p class="chyba-pola" role="alert">' . Sablony::e($chyby[$c]) . '</p>';
            }
        }
        return $h . '</div>';
    }

    /**
     * Jeden malý vstup (riadok zoznamu, rekord, archív).
     * @param array<string, string> $chyby
     */
    private static function vstup(string $meno, string $chybaKluc, string $popis, string $hodnota, array $chyby, bool $enPole = false): string
    {
        return '<label class="' . (isset($chyby[$chybaKluc]) ? 'ma-chybu' : '') . ($enPole ? ' en' : '') . '">' . Sablony::e($popis)
            . '<input type="text" name="' . Sablony::e($meno) . '" value="' . Sablony::e($hodnota) . '">'
            . (isset($chyby[$chybaKluc]) ? '<span class="chyba-pola" role="alert">' . Sablony::e($chyby[$chybaKluc]) . '</span>' : '') . '</label>';
    }

    /**
     * @param array<string, string> $polia pole => popis
     * @param list<array<string, string>> $riadky
     * @param array<string, string> $chyby
     */
    private static function zoznam(string $zoznam, string $nadpis, array $polia, array $riadky, bool $en, array $chyby): string
    {
        $h = '<fieldset><legend>' . Sablony::e($nadpis) . '</legend><div class="zoznam-riadkov" data-zoznam="' . Sablony::e($zoznam) . '">';
        $pocet = count($riadky) + 2; // dva prázdne riadky navyše (bez JavaScriptu), JS pridá ďalšie
        for ($i = 0; $i < $pocet; $i++) {
            $h .= '<div class="riadok">';
            foreach ($polia as $p => $popis) {
                $h .= self::vstup("{$zoznam}[{$i}][{$p}]", "{$zoznam}.{$i}.{$p}", $popis, $riadky[$i][$p] ?? '', $chyby);
                if ($en && in_array($p, Pretek::EN_ZOZNAMY[$zoznam], true)) {
                    $h .= self::vstup("{$zoznam}[{$i}][{$p}_en]", "{$zoznam}.{$i}.{$p}_en", $popis . ' (EN)', $riadky[$i][$p . '_en'] ?? '', $chyby, true);
                }
            }
            $h .= '</div>';
        }
        return $h . '</div><button type="button" class="pridat" data-pridat="' . Sablony::e($zoznam) . '" hidden>+ Pridať riadok</button></fieldset>';
    }
}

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
     */
    public static function formular(string $cesta, string $csrf, array $m, array $chyby, array $pretek, bool $en, array $gpx, array $nahlady): string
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

        $html .= '<form class="editor" method="post" action="' . Sablony::e($cesta) . '?a=pretek_uloz">' . Sablony::csrf($csrf)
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
        $moznosti = '';
        foreach ($gpx as $c => $popis) {
            $moznosti .= '<option value="' . Sablony::e($c) . '">' . Sablony::e($popis) . '</option>';
        }
        $html .= self::pole('gpx', 'GPX trate (adresa alebo súbor z knižnice)', $m['sk']['gpx'] ?? '', null, $chyby, 'text', false, 'gpx-subory');
        $html .= '<datalist id="gpx-subory">' . $moznosti . '</datalist>';
        $html .= '<p class="male">GPX nahráte v časti <a href="' . Sablony::e($cesta) . '?a=subory">Súbory</a>, potom ho vyberte zo zoznamu.'
            . ' Trať na mape (trate.json) sa z GPX zatiaľ negeneruje.</p>';
        $html .= '</fieldset>';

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
            . ' Fotky, logo, trať na mape, karta na úvode klubu a body na mape sa tu neupravujú.</p>';
        $html .= '<div class="tlacidla"><button type="submit" name="krok" value="ulozit">Uložiť koncept</button>'
            . '<button type="submit" name="krok" value="nahlad">Náhľad</button>'
            . '<button class="hlavne" type="submit" name="krok" value="zverejnit">Zverejniť</button></div></form>';

        if ($pretek['ma_koncept']) {
            $html .= '<div class="dalsie"><form method="post" action="' . Sablony::e($cesta) . '?a=pretek_zahodit">' . Sablony::csrf($csrf)
                . '<input type="hidden" name="id" value="' . (int) $pretek['id'] . '"><button type="submit">Zahodiť neuverejnené zmeny</button></form></div>';
        }
        return $html . '<p><a href="' . Sablony::e($cesta) . '?a=preteky">← Späť na preteky</a></p>';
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

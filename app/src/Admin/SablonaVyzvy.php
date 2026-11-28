<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Obsah\VyzvaSprava;

/**
 * HTML obrazovky Výzvy (krok 8). Všetok text (aj mená z rebríčka) ide cez Sablony::e, každý formulár nesie CSRF token.
 * Text výzvy sa do textarea vkladá ako text (escapovaný), nikdy ako HTML.
 */
final class SablonaVyzvy
{
    private const OBDOBIA = ['tyzden' => 'Týždeň', 'mesiac' => 'Mesiac', 'rok' => 'Rok'];
    private const AKCIE_HISTORIE = [
        'uprava' => 'úprava', 'vratenie' => 'vrátenie', 'skrytie' => 'skrytie', 'zobrazenie' => 'zobrazenie', 'zmazanie' => 'zmazanie',
    ];

    /**
     * @param string $den deň, podľa ktorého sa vyberá obdobie (RRRR-MM-DD)
     * @param string $od prvý deň zobrazeného obdobia
     * @param array{predosle:string, dalsie:string} $okolie
     * @param list<array{id:int, meno:string, km:float, vyskove_m:int, obdobie:string, obdobie_od:string, upravene:string, skryte:bool}> $rebricek
     * @param array{nazov:string, text:string, aktivna:bool, upravene:?string} $ulozena
     * @param array{nazov:string, text:string, aktivna:bool} $formular
     * @param list<string> $chyby
     * @param list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}> $historiaVyzvy
     * @param list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}> $historiaZaznamov
     */
    public static function stranka(string $cesta, string $csrf, string $obdobie, string $den, string $od, array $okolie, array $rebricek,
        array $ulozena, array $formular, array $chyby, array $historiaVyzvy, array $historiaZaznamov): string
    {
        $e = Sablony::e(...);
        $odkaz = static fn (string $o, string $d): string => $e($cesta) . '?a=vyzvy&amp;obdobie=' . $e($o) . '&amp;den=' . $e($d);

        $vyber = '<nav class="listy" aria-label="Obdobie">';
        foreach (self::OBDOBIA as $kluc => $nazov) {
            $vyber .= '<a class="tlacidlo' . ($kluc === $obdobie ? ' hlavne' : '') . '" href="' . $odkaz($kluc, $den) . '"'
                . ($kluc === $obdobie ? ' aria-current="page"' : '') . '>' . $e($nazov) . '</a>';
        }
        $vyber .= '</nav>';

        $den_form = '<form class="hladanie" method="get" action="' . $e($cesta) . '"><input type="hidden" name="a" value="vyzvy">'
            . '<input type="hidden" name="obdobie" value="' . $e($obdobie) . '">'
            . '<label>Deň z obdobia <input type="date" name="den" value="' . $e($den) . '" required></label>'
            . '<button type="submit">Zobraziť</button>'
            . '<a class="tlacidlo" href="' . $e($cesta) . '?a=vyzvy&amp;obdobie=' . $e($obdobie) . '">Dnes</a></form>';

        $skryte = count(array_filter($rebricek, static fn (array $z): bool => $z['skryte']));
        $h = '<h2>Rebríček Behaj Čergov</h2>' . $vyber . $den_form
            . '<p class="male">Obdobie od <strong>' . $e($od) . '</strong> · <a href="' . $odkaz($obdobie, $okolie['predosle']) . '">← predošlé</a> · <a href="'
            . $odkaz($obdobie, $okolie['dalsie']) . '">ďalšie →</a> · ' . count($rebricek) . ' záznamov' . ($skryte > 0 ? ', z toho ' . $skryte . ' skrytých' : '')
            . '. Skrytý záznam sa nezobrazuje vo verejnom rebríčku, ale ostáva v databáze. Zmazanie je natrvalo.</p>'
            . self::tabulka($cesta, $csrf, $obdobie, $den, $rebricek)
            . self::historia('Posledné zásahy do rebríčka', $historiaZaznamov, null);

        $lista = (new Lista('Výzva Behaj Čergov', ['f-vyzva']))
            ->hlavne(Lista::tlacidlo('Uložiť a zverejniť výzvu', 'f-vyzva', '', '', 'hlavne'))
            ->stav($ulozena['aktivna'] ? '<span class="stav zverejnene">aktívna na webe</span>' : '<span class="stav">neaktívna (text zo šablóny)</span>')
            ->neulozene($chyby !== [])
            ->upravene($ulozena['upravene'] === null ? '' : $ulozena['upravene']);
        $lista->odkaz('Názov a text výzvy', '#vyzva')->odkaz('Rebríček', '#rebricek')->odkaz('História', $cesta . '?a=historia');
        return $lista->obal(str_replace('<h2>Rebríček Behaj Čergov</h2>', '<h2 id="rebricek">Rebríček Behaj Čergov</h2>', $h)
            . self::chyby($chyby) . self::formular($cesta, $csrf, $ulozena, $formular)
            . self::historia('Zmeny názvu a textu výzvy', $historiaVyzvy, [$cesta, $csrf]));
    }

    /** Otázka „Naozaj zmazať?“ pred natrvalo zmazaním záznamu. @param array{id:int, meno:string, km:float, vyskove_m:int, obdobie:string, obdobie_od:string, upravene:string, skryte:bool} $z */
    public static function potvrdenie(string $cesta, string $csrf, array $z, string $obdobie, string $den): string
    {
        $e = Sablony::e(...);
        $spat = $e($cesta) . '?a=vyzvy&amp;obdobie=' . $e($obdobie) . '&amp;den=' . $e($den);
        $lista = (new Lista('Zmazať záznam'))
            ->hlavne(Lista::tlacidlo('Áno, zmazať natrvalo', 'f-zmazat', '', '', 'nebezpecne'))
            ->hlavne('<a class="tlacidlo" href="' . $spat . '">Nie, späť</a>')
            ->stav('<span class="stav zmeny">zmazanie je natrvalo</span>');
        return $lista->obal('<h2>Zmazať záznam z rebríčka?</h2>'
            . '<p>Záznam <strong>' . $e($z['meno']) . '</strong> (' . $e(number_format($z['km'], 1, ',', ' ')) . ' km, ' . $z['vyskove_m'] . ' m, '
            . $e(self::OBDOBIA[$z['obdobie']] ?? $z['obdobie']) . ' od ' . $e($z['obdobie_od']) . ') sa zmaže <strong>natrvalo</strong>. Vrátiť sa nedá, '
            . 'v histórii ostane len číslo záznamu a obdobie, nie meno. Bežec môže odoslať nový záznam. Ak ho chcete len ukryť z verejného rebríčka, použite Skryť.</p>'
            . '<form method="post" id="f-zmazat" action="' . $e($cesta) . '?a=vyzvy_zmazat" class="tlacidla">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="id" value="' . $z['id'] . '"><input type="hidden" name="potvrdit" value="1">'
            . '<input type="hidden" name="obdobie" value="' . $e($obdobie) . '"><input type="hidden" name="den" value="' . $e($den) . '">'
            . '</form><p class="male">Tlačidlá „Áno, zmazať natrvalo“ a „Nie, späť“ sú v lište.</p>');
    }

    /** @param list<array{id:int, meno:string, km:float, vyskove_m:int, obdobie:string, obdobie_od:string, upravene:string, skryte:bool}> $rebricek */
    private static function tabulka(string $cesta, string $csrf, string $obdobie, string $den, array $rebricek): string
    {
        if ($rebricek === []) {
            return '<p>V tomto období zatiaľ nie je žiadny záznam.</p>';
        }
        $e = Sablony::e(...);
        $r = '';
        foreach ($rebricek as $i => $z) {
            $skryt = static fn (bool $hodnota, string $popis, string $trieda = ''): string => '<form method="post" action="' . $e($cesta) . '?a=vyzvy_skryt">'
                . Sablony::csrf($csrf) . '<input type="hidden" name="id" value="' . $z['id'] . '"><input type="hidden" name="skryt" value="' . ($hodnota ? '1' : '0')
                . '"><input type="hidden" name="obdobie" value="' . $e($obdobie) . '"><input type="hidden" name="den" value="' . $e($den)
                . '"><button type="submit"' . ($trieda === '' ? '' : ' class="' . $trieda . '"') . '>' . $e($popis) . '</button></form>';
            $r .= '<tr' . ($z['skryte'] ? ' class="skryte"' : '') . '><td>' . ($i + 1) . '</td><td>' . $e($z['meno']) . '</td><td>'
                . $e(number_format($z['km'], 1, ',', ' ')) . '</td><td>' . $z['vyskove_m'] . '</td><td>'
                . ($z['skryte'] ? '<span class="stav zmeny">skryté</span>' : '<span class="stav zverejnene">verejné</span>')
                . '</td><td>' . $e($z['upravene']) . ' UTC</td><td class="nastroje">'
                . ($z['skryte'] ? $skryt(false, 'Zobraziť') : $skryt(true, 'Skryť'))
                . '<form method="post" action="' . $e($cesta) . '?a=vyzvy_zmazat">' . Sablony::csrf($csrf)
                . '<input type="hidden" name="id" value="' . $z['id'] . '"><input type="hidden" name="obdobie" value="' . $e($obdobie)
                . '"><input type="hidden" name="den" value="' . $e($den) . '"><button type="submit" class="nebezpecne">Zmazať…</button></form></td></tr>';
        }
        return '<table><thead><tr><th>#</th><th>Meno</th><th>km</th><th>výškové m</th><th>Stav</th><th>Zmenené</th><th>Akcie</th></tr></thead><tbody>'
            . $r . '</tbody></table>';
    }

    /**
     * @param array{nazov:string, text:string, aktivna:bool, upravene:?string} $ulozena
     * @param array{nazov:string, text:string, aktivna:bool} $f
     */
    private static function formular(string $cesta, string $csrf, array $ulozena, array $f): string
    {
        $e = Sablony::e(...);
        return '<h2 id="vyzva">Názov a text výzvy</h2><p class="male">'
            . ($ulozena['aktivna'] ? 'Výzva je <strong>aktívna</strong>: názov a text sa zobrazujú na úvode klubu (upútavka) a názov aj na stránke Výzvy.'
                : 'Výzva <strong>nie je aktívna</strong>: na webe ostáva pôvodný text zo šablóny.')
            . ($ulozena['upravene'] !== null ? ' Naposledy uložené ' . $e($ulozena['upravene']) . ' UTC.' : '')
            . ' Zmena sa po uložení hneď zverejní na webe. Prázdny názov alebo text nechá pôvodný text zo šablóny.</p>'
            . '<form class="editor" id="f-vyzva" method="post" action="' . $e($cesta) . '?a=vyzvy_vyzva">' . Sablony::csrf($csrf)
            . '<div class="pole"><label>Názov (najviac ' . VyzvaSprava::MAX_NAZOV . ' znakov) <input type="text" name="nazov" value="' . $e($f['nazov'])
            . '" maxlength="' . VyzvaSprava::MAX_NAZOV . '"></label></div>'
            . '<div class="pole"><label>Text (HTML: odseky, nadpisy, zoznamy, tučné, kurzíva, odkazy; ostatné sa pri uložení odstráni)'
            . '<textarea name="text" rows="9">' . $e($f['text']) . '</textarea></label></div>'
            . '<label class="zaskrtnutie"><input type="checkbox" name="aktivna" value="1"' . ($f['aktivna'] ? ' checked' : '') . '> Výzva je aktívna (zobrazí sa na webe)</label>'
            . '</form>';
    }

    /** @param list<string> $chyby */
    private static function chyby(array $chyby): string
    {
        if ($chyby === []) {
            return '';
        }
        return '<div class="chyba" role="alert"><ul>' . implode('', array_map(static fn (string $c): string => '<li>' . Sablony::e($c) . '</li>', $chyby)) . '</ul></div>';
    }

    /**
     * @param list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}> $zaznamy
     * @param array{0:string, 1:string}|null $vratit [cesta, csrf]: tlačidlo Vrátiť pri každom riadku (len pre zmeny výzvy)
     */
    private static function historia(string $nadpis, array $zaznamy, ?array $vratit): string
    {
        if ($zaznamy === []) {
            return '';
        }
        $e = Sablony::e(...);
        $r = '';
        foreach ($zaznamy as $z) {
            $r .= '<tr><td>' . $e($z['kedy']) . ' UTC</td><td>' . $e($z['kto']) . '</td><td>' . $e(self::AKCIE_HISTORIE[$z['akcia']] ?? $z['akcia'])
                . '</td><td>' . $e($z['nazov']) . '</td>';
            if ($vratit !== null) {
                $r .= '<td><form method="post" action="' . $e($vratit[0]) . '?a=vyzvy_vratit">' . Sablony::csrf($vratit[1])
                    . '<input type="hidden" name="id" value="' . $z['id'] . '"><button type="submit">Vrátiť stav pred touto zmenou</button></form></td>';
            }
            $r .= '</tr>';
        }
        return '<h3>' . $e($nadpis) . '</h3><table><thead><tr><th>Kedy</th><th>Kto</th><th>Čo</th><th>Položka</th>'
            . ($vratit !== null ? '<th></th>' : '') . '</tr></thead><tbody>' . $r . '</tbody></table>';
    }
}

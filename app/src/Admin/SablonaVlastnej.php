<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Obsah\VlastnaFormular;

/**
 * HTML vlastných stránok z blokov (úprava 8): zoznam v Stránkach, formulár Nová stránka a editor blokov.
 * Každý POST formulár so Sablony::csrf(), všetok text cez Sablony::e(). Poradie blokov menia tlačidlá ↑ ↓ (odoslanie
 * formulára bez uloženia, ako menu vo Vzhľade webu), takže editor funguje aj bez JavaScriptu.
 */
final class SablonaVlastnej
{
    public const WEBY = ['klub' => 'Klub (cergovrun.sk)', 'hreben' => 'Beh hrebeňom Čergova', 'umirak' => 'Čergovský umirak'];

    /**
     * @param list<array{id:int, web:string, slug:string, nazov:string, stav:string, ma_koncept:bool, upravene:string, upravil:string}> $stranky
     * @param array<string, string> $adresy kľúč webu => adresa zverejneného webu
     */
    public static function zoznam(string $cesta, array $stranky, bool $smieNovu, array $adresy): string
    {
        $e = Sablony::e(...);
        $h = '<h2>Vlastné stránky</h2><p class="male">Stránky z blokov (nadpis, text, obrázok, odkaz, súbor) na adrese <code>&lt;web&gt;/&lt;adresa&gt;/</code>. '
            . 'Rozloženie je automatické: na počítači vedľa seba, na mobile pod sebou.</p>';
        if ($smieNovu) {
            $h .= '<p><a class="tlacidlo hlavne" href="' . $e($cesta) . '?a=vlastna_nova">+ Nová stránka</a></p>';
        }
        if ($stranky === []) {
            return $h . '<p class="male">Zatiaľ žiadna vlastná stránka.</p>';
        }
        $riadky = '';
        foreach ($stranky as $s) {
            $odkaz = $e($cesta) . '?a=vlastna&amp;id=' . $s['id'];
            $stav = ($s['stav'] === 'zverejnene' ? '<span class="stav zverejnene">zverejnená</span>' : '<span class="stav">koncept, na webe nie je</span>')
                . ($s['ma_koncept'] ? ' <span class="stav zmeny">neuverejnené zmeny</span>' : '');
            $adresa = ($adresy[$s['web']] ?? '') . $s['slug'] . '/';
            $riadky .= '<tr><td><a href="' . $odkaz . '">' . $e($s['nazov'] !== '' ? $s['nazov'] : $s['slug']) . '</a><br><span class="male"><code>'
                . $e(self::WEBY[$s['web']] ?? $s['web']) . ' · ' . $e($s['slug']) . '/</code>'
                . ($s['stav'] === 'zverejnene' ? ' · <a href="' . $e($adresa) . '" target="_blank" rel="noopener">na webe</a>' : '') . '</span></td><td>' . $stav . '</td><td>'
                . $e($s['upravene'] . ' UTC · ' . $s['upravil']) . '</td><td><a class="tlacidlo" href="' . $odkaz . '">Upraviť</a></td></tr>';
        }
        return $h . '<table class="zoznam"><thead><tr><th>Stránka</th><th>Stav</th><th>Naposledy upravené</th><th></th></tr></thead><tbody>'
            . $riadky . '</tbody></table>';
    }

    /**
     * @param array<string, string> $h hodnoty (web, nazov, slug)
     * @param array<string, string> $chyby
     */
    public static function nova(string $cesta, string $csrf, array $h, array $chyby): string
    {
        $e = Sablony::e(...);
        $weby = '';
        foreach (self::WEBY as $k => $n) {
            $weby .= '<option value="' . $k . '"' . (($h['web'] ?? 'klub') === $k ? ' selected' : '') . '>' . $e($n) . '</option>';
        }
        return ($chyby !== [] ? Sablony::sprava('Stránka sa nevytvorila, opravte označené polia.', true) : '')
            . '<p class="male">Stránka vznikne ako koncept (na webe nie je). Doplníte do nej bloky a zverejníte ju. Adresa = adresa webu + adresa stránky, '
            . 'napr. <code>cergovrun.sk/ubytovanie/</code>.</p>'
            . '<form class="editor" method="post" action="' . $e($cesta) . '?a=vlastna_vytvor">' . Sablony::csrf($csrf)
            . self::pole('f-web', 'Web', '<select id="f-web" name="web">' . $weby . '</select>', $chyby['web'] ?? null)
            . self::pole('f-nazov', 'Nadpis stránky', '<input id="f-nazov" type="text" name="nazov" required maxlength="' . VlastnaFormular::MAX['nazov'] . '" value="'
                . $e($h['nazov'] ?? '') . '">', $chyby['nazov'] ?? null)
            . self::pole('f-slug', 'Adresa (nepovinné)', '<input id="f-slug" type="text" name="slug" maxlength="40" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="'
                . $e($h['slug'] ?? '') . '" placeholder="vytvorí sa z nadpisu"><small class="male">Malé písmená bez diakritiky, číslice a pomlčky, 2–40 znakov.</small>',
                $chyby['slug'] ?? null)
            . '<div class="tlacidla"><button class="hlavne" type="submit">Vytvoriť stránku</button></div></form>'
            . '<p><a href="' . $e($cesta) . '?a=stranky">← Späť na stránky</a></p>';
    }

    /**
     * @param array{id:int, web:string, slug:string, stav:string, verzia:int, ma_koncept:bool} $s
     * @param array{nazov:string, uvod:string, bloky:list<array<string, string>>} $m
     * @param array<string, string> $chyby
     * @param array<string, string> $obrazky [cesta => popis]
     * @param array<string, string> $subory [cesta => popis]
     * @param list<array{0:string, 1:string}> $nahlady
     * @param array{admin:bool, hlavny:bool, historia:bool} $prava
     */
    public static function editor(string $cesta, string $csrf, array $s, array $m, array $chyby, array $obrazky, array $subory, array $nahlady,
        string $adresa, array $prava, string $info = ''): string
    {
        $e = Sablony::e(...);
        $h = '';
        foreach ($nahlady as [$text, $url]) {
            $h .= '<p class="sprava" role="status">Náhľad je pripravený: <a href="' . $e($url) . '" target="_blank" rel="noopener">' . $e($text) . '</a> (nič sa nezverejnilo).</p>';
        }
        $h .= Sablony::sprava($info);
        $zverejnena = $s['stav'] === 'zverejnene';
        $h .= '<p class="info">Stav: ' . ($zverejnena ? '<span class="stav zverejnene">zverejnená</span>' : '<span class="stav">koncept, na webe nie je</span>')
            . ($s['ma_koncept'] ? ' <span class="stav zmeny">neuverejnené zmeny (na webe je staršia verzia)</span>' : '')
            . ' · web: <code>' . $e(self::WEBY[$s['web']] ?? $s['web']) . '</code> · adresa: '
            . ($zverejnena ? '<a href="' . $e($adresa) . '" target="_blank" rel="noopener">' . $e($adresa) . '</a>' : '<code>' . $e($adresa) . '</code>') . '</p>';
        if ($chyby !== []) {
            $h .= Sablony::sprava('Stránka sa neuložila, opravte označené polia (' . count($chyby) . ').', true);
        }
        $h .= '<form class="editor" id="f-editor" method="post" action="' . $e($cesta) . '?a=vlastna_uloz">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="id" value="' . $s['id'] . '"><input type="hidden" name="verzia" value="' . $s['verzia'] . '">'
            . '<button type="submit" name="krok" value="ulozit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px">Uložiť</button>'
            . self::pole('f-nazov', 'Nadpis stránky', '<input id="f-nazov" type="text" name="nazov" required maxlength="' . VlastnaFormular::MAX['nazov']
                . '" value="' . $e($m['nazov']) . '">', $chyby['nazov'] ?? null)
            . self::pole('f-uvod', 'Úvodný text (nepovinné, zobrazí sa pod nadpisom a vo vyhľadávačoch)', '<textarea id="f-uvod" name="uvod" rows="3" maxlength="'
                . VlastnaFormular::MAX['uvod'] . '">' . $e($m['uvod']) . '</textarea>', $chyby['uvod'] ?? null);
        if (isset($chyby['bloky'])) {
            $h .= Sablony::sprava($chyby['bloky'], true);
        }
        $bloky = $m['bloky'] === [] ? [array_fill_keys(['nadpis', 'text', 'obrazok', 'alt', 'odkaz_text', 'odkaz', 'subor', 'subor_text'], '')] : $m['bloky'];
        $posledny = count($bloky) - 1;
        foreach ($bloky as $i => $b) {
            $h .= self::blok($i, $b, $chyby, $obrazky, $subory, $i === $posledny);
        }
        $h .= '<p class="male">Každá časť bloku je nepovinná; prázdny blok sa neuloží. Na počítači sú bloky vedľa seba (2–3 v riadku podľa šírky), na mobile pod sebou.</p>'
            . '<div class="tlacidla"><button type="submit" name="akcia" value="pridat"' . (count($bloky) >= VlastnaFormular::MAX_BLOKOV ? ' disabled' : '') . '>+ Pridať blok</button></div>'
            . '</form>';
        $lista = (new Lista($m['nazov'] !== '' ? $m['nazov'] : 'Vlastná stránka', ['f-editor']))
            ->kroky('f-editor', 'Uložiť koncept', $zverejnena || $prava['admin'])
            ->stav(($zverejnena ? '<span class="stav zverejnene">zverejnená</span>' : '<span class="stav">koncept, na webe nie je</span>')
                . ($s['ma_koncept'] ? ' <span class="stav zmeny">neuverejnené zmeny</span>' : ''))
            ->neulozene($chyby !== [] || $info !== '')
            ->upravene((string) ($s['upravene'] ?? ''), (string) ($s['upravil'] ?? ''));
        if (!$zverejnena && !$prava['admin']) {
            $lista->info('Prvé zverejnenie novej stránky robí admin.');
        }
        foreach ($nahlady as [$text, $url]) {
            $lista->odkaz('Náhľad: ' . $text, $url, true);
        }
        if ($zverejnena) {
            $lista->odkaz('Stránka na webe', $adresa, true);
        }
        if ($s['ma_koncept']) {
            $lista->dalsie(self::tlacidlo($cesta, $csrf, 'vlastna_zahodit', $s['id'], 'Zahodiť neuverejnené zmeny'));
        }
        if ($prava['admin']) {
            $h .= '<h2>Adresa a viditeľnosť</h2><form class="editor" method="post" action="' . $e($cesta) . '?a=vlastna_adresa">' . Sablony::csrf($csrf)
                . '<input type="hidden" name="id" value="' . $s['id'] . '"><input type="hidden" name="verzia" value="' . $s['verzia'] . '">'
                . self::pole('f-slug', 'Adresa stránky', '<input id="f-slug" type="text" name="slug" required maxlength="40" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="'
                    . $e($s['slug']) . '">', $chyby['slug'] ?? null)
                . '<div class="tlacidla"><button type="submit">Zmeniť adresu</button></div>'
                . '<p class="male">Neuložené zmeny blokov sa pri zmene adresy nezachovajú. Položka v menu ostane (vedie na novú adresu); staré odkazy na stránku prestanú fungovať.</p></form>';
            if ($zverejnena) {
                $lista->dalsie(self::tlacidlo($cesta, $csrf, 'vlastna_skryt', $s['id'], 'Skryť z webu (späť na koncept)'));
            }
        }
        if ($prava['hlavny']) {
            $lista->dalsie('<form method="post" action="' . $e($cesta) . '?a=vlastna_zmazat">' . Sablony::csrf($csrf)
                . '<input type="hidden" name="id" value="' . $s['id'] . '"><label><input type="checkbox" name="potvrdit" value="1" required> Naozaj zmazať</label> '
                . '<button class="nebezpecne" type="submit">Zmazať stránku</button></form><p class="male">Zmazanú stránku vrátite v Histórii.</p>');
        }
        if ($prava['historia']) {
            $h .= '<p class="male"><a href="' . $e($cesta) . '?a=historia&amp;polozka=' . $s['id'] . '">História zmien tejto stránky</a> (tlačidlo Vrátiť).</p>';
            $lista->odkaz('História zmien', $cesta . '?a=historia&polozka=' . $s['id']);
        }
        $lista->odkaz('← Späť na stránky', $cesta . '?a=stranky');
        return $lista->obal($h . '<p><a href="' . $e($cesta) . '?a=stranky">← Späť na stránky</a></p>');
    }

    /**
     * @param array<string, string> $b
     * @param array<string, string> $chyby
     * @param array<string, string> $obrazky
     * @param array<string, string> $subory
     */
    private static function blok(int $i, array $b, array $chyby, array $obrazky, array $subory, bool $posledny): string
    {
        $e = Sablony::e(...);
        $id = static fn (string $k): string => 'f-b' . $i . '-' . $k;
        $meno = static fn (string $k): string => 'b[' . $i . '][' . $k . ']';
        $ch = static fn (string $k): ?string => $chyby[$i . '.' . $k] ?? null;
        $vyber = static function (string $k, array $zoznam, string $prazdne) use ($b, $e, $id, $meno): string {
            $o = '<option value="">' . $e($prazdne) . '</option>';
            if ($b[$k] !== '' && !array_key_exists($b[$k], $zoznam)) {
                $zoznam = [$b[$k] => $b[$k] . ' (mimo knižnice)'] + $zoznam;
            }
            foreach ($zoznam as $c => $popis) {
                $o .= '<option value="' . $e($c) . '"' . ((string) $c === $b[$k] ? ' selected' : '') . '>' . $e($popis) . '</option>';
            }
            return '<select id="' . $id($k) . '" name="' . $meno($k) . '">' . $o . '</select>';
        };
        $text = static fn (string $k, string $n, int $max, string $ph = ''): string => self::pole($id($k), $n, '<input id="' . $id($k) . '" type="text" name="'
            . $meno($k) . '" maxlength="' . $max . '" value="' . $e($b[$k]) . '"' . ($ph !== '' ? ' placeholder="' . $e($ph) . '"' : '') . '>', $ch($k));
        $n = $i + 1;
        return '<fieldset class="blok"><legend>Blok ' . $n . '</legend>'
            . $text('nadpis', 'Nadpis', VlastnaFormular::MAX['nadpis'])
            . self::pole($id('text'), 'Text', '<div class="nastroje" data-pre="' . $id('text') . '" data-bez-nadpisu hidden></div><textarea id="' . $id('text')
                . '" name="' . $meno('text') . '" rows="6">' . $e($b['text']) . '</textarea><small class="male">Odseky, tučné, kurzíva, odkaz, zoznam. '
                . 'Bez značiek: prázdny riadok = nový odsek.</small>', $ch('text'))
            . self::pole($id('obrazok'), 'Obrázok z knižnice', $vyber('obrazok', $obrazky, '— bez obrázka —'), $ch('obrazok'))
            . $text('alt', 'Popis obrázka (alt, pre nevidiacich a vyhľadávače)', VlastnaFormular::MAX['alt'], 'prázdne = popis z knižnice')
            . $text('odkaz_text', 'Text odkazu', VlastnaFormular::MAX['odkaz_text'])
            . $text('odkaz', 'Adresa odkazu', 300, 'https://… alebo /cesta/')
            . self::pole($id('subor'), 'Súbor na stiahnutie z knižnice', $vyber('subor', $subory, '— bez súboru —'), $ch('subor'))
            . $text('subor_text', 'Text odkazu na súbor', VlastnaFormular::MAX['subor_text'], 'prázdne = názov z knižnice')
            . '<div class="tlacidla">'
            . '<button type="submit" name="akcia" value="hore:' . $i . '"' . ($i === 0 ? ' disabled' : '') . ' aria-label="Posunúť blok ' . $n . ' vyššie">↑</button>'
            . '<button type="submit" name="akcia" value="dole:' . $i . '"' . ($posledny ? ' disabled' : '') . ' aria-label="Posunúť blok ' . $n . ' nižšie">↓</button>'
            . '<button type="submit" name="akcia" value="odobrat:' . $i . '" class="nebezpecne" aria-label="Odstrániť blok ' . $n . '">Odstrániť blok</button>'
            . '</div></fieldset>';
    }

    private static function pole(string $id, string $nazov, string $vstup, ?string $chyba): string
    {
        return '<div class="pole' . ($chyba !== null ? ' ma-chybu' : '') . '"><label for="' . Sablony::e($id) . '">' . Sablony::e($nazov) . '</label>'
            . $vstup . ($chyba !== null ? '<span class="chyba-pola" role="alert">' . Sablony::e($chyba) . '</span>' : '') . '</div>';
    }

    private static function tlacidlo(string $cesta, string $csrf, string $akcia, int $id, string $text): string
    {
        return '<form method="post" action="' . Sablony::e($cesta) . '?a=' . $akcia . '">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="id" value="' . $id . '"><button type="submit">' . Sablony::e($text) . '</button></form>';
    }
}

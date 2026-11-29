<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/**
 * HTML obrazoviek Stránok: zoznam stránok webov a editor polí jednej stránky podľa definície (stranky/polia.json).
 * Pravidlá ako v ostatných šablónach: každý POST formulár so Sablony::csrf(), všetok text ide cez Sablony::e().
 */
final class SablonaStranok
{
    private const WEBY = ['klub' => 'Klub (cergovrun.sk)', 'hreben' => 'Beh hrebeňom Čergova', 'umirak' => 'Čergovský umirak'];
    private const SKUPINY = ['meta' => 'Stránka vo vyhľadávačoch a pri zdieľaní', 'sablona' => 'Texty na stránke', 'klub' => 'Údaje klubu (zobrazia sa na stránke)'];

    /**
     * @param array<string, array{web:string, vystup:string, nazov:string, poznamka:string, polia:list<array<string, mixed>>}> $stranky
     * @param array<string, array{id:int, stav:string, ma_koncept:bool, upravene:string, upravil:string}> $riadky
     */
    public static function zoznam(string $cesta, array $stranky, array $riadky): string
    {
        $html = '<p class="male">Texty, nadpisy, obrázky a odkazy stránok. Zmena sa na webe prejaví po Zverejniť, predtým si ju môžete pozrieť v náhľade. '
            . 'Rozloženie stránok sa nemení. Články, preteky, fotky, menu a pätička sa upravujú v svojich častiach administrácie.</p>';
        $podla = [];
        foreach ($stranky as $kluc => $s) {
            $podla[$s['web']][$kluc] = $s;
        }
        foreach ($podla as $web => $zoznam) {
            $riadkyHtml = '';
            foreach ($zoznam as $kluc => $s) {
                $r = $riadky[$kluc] ?? null;
                $stav = $r === null ? '<span class="stav">predvolené texty</span>'
                    : ($r['stav'] === 'zverejnene' ? '<span class="stav zverejnene">upravené, zverejnené</span>' : '<span class="stav">koncept, na webe nie je</span>')
                    . ($r !== null && $r['ma_koncept'] ? ' <span class="stav zmeny">neuverejnené zmeny</span>' : '');
                $riadkyHtml .= '<tr><td><a href="' . Sablony::e($cesta) . '?a=stranka&amp;k=' . Sablony::e(rawurlencode($kluc)) . '">' . Sablony::e($s['nazov']) . '</a>'
                    . '<br><span class="male"><code>' . Sablony::e($s['vystup']) . '</code></span></td><td>' . $stav . '</td><td>'
                    . ($r === null ? '' : Sablony::e($r['upravene'] . ' UTC · ' . $r['upravil'])) . '</td>'
                    . '<td><a class="tlacidlo" href="' . Sablony::e($cesta) . '?a=stranka&amp;k=' . Sablony::e(rawurlencode($kluc)) . '">Upraviť</a></td></tr>';
            }
            $html .= '<h2>' . Sablony::e(self::WEBY[$web] ?? $web) . '</h2><table class="zoznam"><thead><tr><th>Stránka</th><th>Stav</th><th>Naposledy upravené</th><th></th></tr></thead><tbody>'
                . $riadkyHtml . '</tbody></table>';
        }
        return $html;
    }

    /**
     * @param array{web:string, vystup:string, nazov:string, poznamka:string, polia:list<array<string, mixed>>} $s
     * @param array<string, string> $hodnoty zobrazené hodnoty podľa id poľa
     * @param array<string, string> $predvolene
     * @param array<string, string> $chyby
     * @param array{id:int, stav:string, verzia:int, ma_koncept:bool}|null $riadok
     * @param array<string, string> $obrazky [cesta => popis]
     * @param list<array{0:string, 1:string}> $nahlady
     * @param array<string, string> $subory [cesta => názov] súbory knižnice pre tlačidlo „Odkaz na súbor“
     */
    public static function formular(string $cesta, string $csrf, string $kluc, array $s, array $hodnoty, array $predvolene, array $chyby,
        ?array $riadok, array $obrazky, array $nahlady, bool $smieHistoriu = false, array $subory = []): string
    {
        $html = '';
        foreach ($nahlady as [$text, $url]) {
            $html .= '<p class="sprava" role="status">Náhľad je pripravený: <a href="' . Sablony::e($url) . '" target="_blank" rel="noopener">'
                . Sablony::e($text) . '</a> (nič sa nezverejnilo).</p>';
        }
        $znacka = $riadok === null ? '<span class="stav">predvolené texty</span>'
            : ($riadok['stav'] === 'zverejnene' ? '<span class="stav zverejnene">upravené, zverejnené</span>' : '<span class="stav">koncept, na webe nie je</span>')
            . ($riadok['ma_koncept'] ? ' <span class="stav zmeny">neuverejnené zmeny (na webe je staršia verzia)</span>' : '');
        $html .= '<p class="info">Stav: ' . $znacka . ' · web: <code>' . Sablony::e($s['web']) . '</code> · stránka: <code>' . Sablony::e($s['vystup']) . '</code></p>';
        if ($s['poznamka'] !== '') {
            $html .= '<p class="male">' . Sablony::e($s['poznamka']) . '</p>';
        }
        if ($chyby !== []) {
            $html .= Sablony::sprava('Stránka sa neuložila, opravte označené polia (' . count($chyby) . ').', true);
        }
        $html .= '<form class="editor" id="f-editor" method="post" action="' . Sablony::e($cesta) . '?a=stranka_uloz">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="k" value="' . Sablony::e($kluc) . '">'
            . '<input type="hidden" name="verzia" value="' . ($riadok === null ? 0 : (int) $riadok['verzia']) . '">';
        $podla = [];
        foreach ($s['polia'] as $p) {
            $podla[(string) $p['kam']][] = $p;
        }
        foreach (self::SKUPINY as $kam => $nadpis) {
            if (!isset($podla[$kam])) {
                continue;
            }
            $html .= '<fieldset><legend>' . Sablony::e($nadpis) . '</legend>';
            foreach ($podla[$kam] as $p) {
                $html .= self::pole($p, $hodnoty[(string) $p['id']] ?? '', $predvolene[(string) $p['id']] ?? '', $chyby[(string) $p['id']] ?? null, $obrazky, $subory);
            }
            $html .= '</fieldset>';
        }
        $html .= '<p class="male">Prázdne pole alebo text rovnaký ako predvolený znamená, že platí predvolený text. Anglická stránka má vlastné polia (stránka s „anglicky“ v názve).</p>';
        $html .= '</form>';
        $lista = (new Lista((string) ($s['nazov'] ?? 'Stránka'), ['f-editor']))->kroky('f-editor')->stav($znacka)->neulozene($chyby !== []);
        $lista->upravene((string) ($riadok['upravene'] ?? ''), (string) ($riadok['upravil'] ?? ''));
        foreach ($nahlady as [$text, $url]) {
            $lista->odkaz('Náhľad: ' . $text, $url, true);
        }
        if ($riadok !== null && ($riadok['ma_koncept'] || $riadok['stav'] === 'koncept')) {
            $lista->dalsie('<form method="post" action="' . Sablony::e($cesta) . '?a=stranka_zahodit">' . Sablony::csrf($csrf)
                . '<input type="hidden" name="k" value="' . Sablony::e($kluc) . '"><button type="submit">'
                . ($riadok['stav'] === 'koncept' ? 'Zahodiť úpravy (vrátiť predvolené texty)' : 'Zahodiť neuverejnené zmeny') . '</button></form>');
        }
        if ($riadok !== null && $smieHistoriu) {
            $html .= '<p class="male"><a href="' . Sablony::e($cesta) . '?a=historia&amp;polozka=' . (int) $riadok['id'] . '">História zmien tejto stránky</a> (tlačidlo Vrátiť).</p>';
            $lista->odkaz('História zmien', $cesta . '?a=historia&polozka=' . (int) $riadok['id']);
        }
        $lista->odkaz('← Späť na stránky', $cesta . '?a=stranky');
        return $lista->obal($html . '<p><a href="' . Sablony::e($cesta) . '?a=stranky">← Späť na stránky</a></p>');
    }

    /** @param array<string, mixed> $p @param array<string, string> $obrazky */
    private static function pole(array $p, string $hodnota, string $predvolene, ?string $chyba, array $obrazky, array $subory = []): string
    {
        $id = 'f-' . $p['id'];
        $meno = 'p[' . $p['id'] . ']';
        $max = (int) ($p['max'] ?? 0);
        $typ = (string) $p['typ'];
        $atr = ($max > 0 && $typ !== 'cislo' && $typ !== 'obrazok' ? ' maxlength="' . $max . '"' : '');
        if ($typ === 'dlhy' || $typ === 'html') {
            $vstup = ($typ === 'html' ? Sablony::panelEditora($id, $subory, true) : '') . '<textarea id="' . Sablony::e($id) . '" name="' . Sablony::e($meno) . '" rows="' . ($typ === 'html' && $max > 1000 ? 10 : 3) . '"' . $atr . '>'
                . Sablony::e($hodnota) . '</textarea>';
        } elseif ($typ === 'obrazok') {
            $moznosti = '<option value="">' . Sablony::e($predvolene === '' ? '— obrázok webu —' : '— predvolený (' . $predvolene . ') —') . '</option>';
            $zoznam = $obrazky;
            foreach ([$hodnota, $predvolene] as $c) {
                if ($c !== '' && !array_key_exists($c, $zoznam)) {
                    $zoznam = [$c => $c . ' (mimo knižnice)'] + $zoznam;
                }
            }
            foreach ($zoznam as $c => $popis) {
                $moznosti .= '<option value="' . Sablony::e($c) . '"' . ((string) $c === $hodnota && $hodnota !== $predvolene ? ' selected' : '') . '>' . Sablony::e($popis) . '</option>';
            }
            $vstup = '<select id="' . Sablony::e($id) . '" name="' . Sablony::e($meno) . '">' . $moznosti . '</select>';
        } else {
            $druh = $typ === 'cislo' ? 'number' : ($typ === 'datum' ? 'date' : 'text');
            $vstup = '<input id="' . Sablony::e($id) . '" type="' . $druh . '" name="' . Sablony::e($meno) . '"' . $atr
                . ($typ === 'cislo' ? ' min="0" max="' . $max . '"' : '') . ' value="' . Sablony::e($hodnota) . '">';
        }
        $pomoc = $predvolene !== '' && $hodnota !== $predvolene && $typ !== 'obrazok'
            ? '<small class="male">Predvolené: ' . Sablony::e(mb_strimwidth($predvolene, 0, 120, '…')) . '</small>' : '';
        return '<div class="pole' . ($chyba !== null ? ' ma-chybu' : '') . '"><label for="' . Sablony::e($id) . '">' . Sablony::e($p['nazov']) . '</label>'
            . $vstup . $pomoc . ($chyba !== null ? '<span class="chyba-pola" role="alert">' . Sablony::e($chyba) . '</span>' : '') . '</div>';
    }
}

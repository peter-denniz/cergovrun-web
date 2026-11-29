<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/**
 * HTML editora článku Noviniek (nový článok aj úprava). Šablónu napísal Qwen podľa vzoru SablonyNovinky,
 * CSRF v malých formulároch a closure doplnené ručne. Každá hodnota ide cez Sablony::e(), každý POST má CSRF.
 */
final class SablonaClanku
{
    private static function pole(string $kluc, string $popis, string $vstup, array $chyby): string
    {
        return '<div class="pole' . (isset($chyby[$kluc]) ? ' ma-chybu' : '') . '"><label for="f-' . Sablony::e($kluc) . '">' . Sablony::e($popis) . '</label>' . $vstup . (isset($chyby[$kluc]) ? '<p class="chyba-pola" role="alert">' . Sablony::e($chyby[$kluc]) . '</p>' : '') . '</div>';
    }

    /**
     * @param array<string, string> $h hodnoty polí: slug, nazov, datum, kategoria, obrazok, obrazok_popis, perex, obsah, ukazka ('1' alebo '')
     * @param array<string, string> $chyby pole => text chyby
     * @param array{id:int, stav:string, verzia:int, ma_koncept:bool}|null $clanok null = nový článok
     * @param list<string> $obrazky cesty fotiek, napr. 'galeria/x.jpg'
     * @param list<string> $kategorie
     * @param array<string, string> $subory [cesta => názov] súbory knižnice pre tlačidlo „Odkaz na súbor“
     */
    public static function formular(string $cesta, string $csrf, array $h, array $chyby, ?array $clanok, array $obrazky, array $kategorie, ?string $nahladUrl, bool $smieHistoriu = false, array $subory = []): string
    {
        $html = '';

        if ($nahladUrl !== null) {
            $html .= '<p class="sprava" role="status">Náhľad je pripravený: <a href="' . Sablony::e($nahladUrl) . '" target="_blank" rel="noopener">otvoriť náhľad</a> (nič sa nezverejnilo).</p>';
        }

        if ($clanok !== null) {
            $stavText = SablonyNovinky::STAV[$clanok['stav']] ?? $clanok['stav'];
            $znacka = '<span class="stav ' . Sablony::e($clanok['stav']) . '">' . Sablony::e($stavText) . '</span>';
            if ($clanok['ma_koncept']) {
                $znacka .= ' <span class="stav zmeny">neuverejnené zmeny (na webe je staršia verzia)</span>';
            }
            $html .= '<p class="info">Stav: ' . $znacka . '</p>';
        }

        $html .= '<form class="editor" id="f-editor" method="post" action="' . Sablony::e($cesta) . '?a=novinka_uloz">';
        $html .= Sablony::csrf($csrf);
        $html .= '<input type="hidden" name="id" value="' . ($clanok !== null ? (int) $clanok['id'] : '') . '">';
        $html .= '<input type="hidden" name="verzia" value="' . ($clanok !== null ? (int) $clanok['verzia'] : '0') . '">';

        $html .= self::pole('nazov', 'Nadpis', '<input id="f-nazov" type="text" name="nazov" required maxlength="160" value="' . Sablony::e($h['nazov'] ?? '') . '">', $chyby);
        if ($clanok === null) {
            $html .= self::pole('slug', 'Adresa článku (novinky/#…)', '<input id="f-slug" type="text" name="slug" maxlength="120" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="vytvorí sa z nadpisu" value="' . Sablony::e($h['slug'] ?? '') . '">', $chyby);
        } else {
            $html .= '<input id="f-slug" type="text" value="' . Sablony::e($h['slug'] ?? '') . '" readonly>';
            $html .= '<p class="male">Adresa sa po vytvorení nemení.</p>';
        }
        $html .= self::pole('datum', 'Dátum', '<input id="f-datum" type="date" name="datum" value="' . Sablony::e($h['datum'] ?? '') . '">', $chyby);
        $html .= '<p class="male">Prázdny dátum = ukážkový alebo pripravovaný článok.</p>';
        $html .= self::pole('kategoria', 'Kategória', '<input id="f-kategoria" type="text" name="kategoria" list="kategorie" required maxlength="40" value="' . Sablony::e($h['kategoria'] ?? '') . '"><datalist id="kategorie">' . implode('', array_map(function (string $kategoria): string {
            return '<option value="' . Sablony::e($kategoria) . '">' . Sablony::e($kategoria) . '</option>';
        }, $kategorie)) . '</datalist>', $chyby);
        $html .= self::pole('perex', 'Perex (úvod pod nadpisom)', '<textarea id="f-perex" name="perex" rows="3" maxlength="600">' . Sablony::e($h['perex'] ?? '') . '</textarea>', $chyby);
        $html .= self::pole('obsah', 'Text článku', Sablony::panelEditora('f-obsah', $subory) . '<textarea id="f-obsah" name="obsah" rows="16">' . Sablony::e($h['obsah'] ?? '') . '</textarea>', $chyby);
        $html .= '<p class="male">Povolené: odseky, nadpisy, tučné, kurzíva, odkazy a zoznamy. Ostatné sa pri uložení odstráni.</p>';
        $moznosti = '';
        foreach ($obrazky as $obrazok => $text) {
            $obrazok = is_int($obrazok) ? (string) $text : (string) $obrazok;
            $moznosti .= '<option value="' . Sablony::e($obrazok) . '"' . ($obrazok === ($h['obrazok'] ?? '') ? ' selected' : '') . '>' . Sablony::e($text) . '</option>';
        }
        $html .= self::pole('obrazok', 'Hlavná fotka', '<select id="f-obrazok" name="obrazok"><option value="">bez fotky</option>' . $moznosti . '</select>', $chyby);
        $html .= '<p class="male">Novú fotku nahráte v časti <a href="' . Sablony::e($cesta) . '?a=fotky">Fotky</a> (zmenší sa sama, bez EXIF); popis sa doplní z knižnice.</p>';
        $html .= self::pole('obrazok_popis', 'Popis fotky', '<input id="f-obrazok_popis" type="text" name="obrazok_popis" maxlength="200" value="' . Sablony::e($h['obrazok_popis'] ?? '') . '">', $chyby);
        $html .= '<label class="zaskrtnutie"><input type="checkbox" name="ukazka" value="1"' . (($h['ukazka'] ?? '') === '1' ? ' checked' : '') . '> Ukážkový článok (na webe na konci, so štítkom)</label>';
        $html .= '</form>';
        $lista = (new Lista($clanok === null ? 'Nový článok' : 'Článok', ['f-editor']))->kroky('f-editor')->neulozene($chyby !== []);

        if ($clanok !== null) {
            $dalsie = '';
            if ($clanok['stav'] === 'zverejnene') {
                $dalsie .= '<form method="post" action="' . Sablony::e($cesta) . '?a=novinka_stiahnut">' . Sablony::csrf($csrf) . '<input type="hidden" name="id" value="' . (int) $clanok['id'] . '"><button type="submit">Stiahnuť z webu</button></form>';
            }
            if ($clanok['ma_koncept']) {
                $dalsie .= '<form method="post" action="' . Sablony::e($cesta) . '?a=novinka_zahodit">' . Sablony::csrf($csrf) . '<input type="hidden" name="id" value="' . (int) $clanok['id'] . '"><button type="submit">Zahodiť neuverejnené zmeny</button></form>';
            }
            if ($clanok['stav'] === 'koncept') {
                $dalsie .= '<form method="post" action="' . Sablony::e($cesta) . '?a=novinka_zmazat">' . Sablony::csrf($csrf) . '<input type="hidden" name="id" value="' . (int) $clanok['id'] . '"><button class="nebezpecne" type="submit">Zmazať koncept</button></form>';
            }
            $lista->stav($znacka)->dalsie($dalsie);
            if ($smieHistoriu) {
                $lista->odkaz('História zmien článku', $cesta . '?a=historia&polozka=' . (int) $clanok['id']);
            }
        }
        if ($nahladUrl !== null) {
            $lista->odkaz('Otvoriť náhľad', $nahladUrl, true);
        }
        $lista->odkaz('← Späť na zoznam', $cesta . '?a=novinky');

        $html .= '<p><a href="' . Sablony::e($cesta) . '?a=novinky">← Späť na zoznam</a></p>';

        return $lista->obal($html);
    }
}

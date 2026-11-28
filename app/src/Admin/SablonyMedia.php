<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Media\Kniznica;
use Cergovrun\Media\Limity;
use Cergovrun\Media\Spracovanie;

/** HTML stránok Fotky, Galéria a Súbory (krok 6). Každá hodnota ide cez Sablony::e(), každý POST má CSRF. */
final class SablonyMedia
{
    /**
     * @param list<array<string, mixed>> $fotky
     * @param array<int, list<string>> $pouzitia
     */
    public static function fotky(string $cesta, string $csrf, array $fotky, array $pouzitia): string
    {
        $c = Sablony::e($cesta);
        $max = Limity::najvacsiaFotka((new Spracovanie())->maxBajtovFotky);
        $naraz = Limity::naraz();
        $html = '<form class="editor" method="post" enctype="multipart/form-data" action="' . $c . '?a=fotky_nahrat">' . Sablony::csrf($csrf)
            . '<div class="pole"><label for="f-fotky">Nahrať fotky (JPEG, PNG alebo WebP, najviac ' . Limity::mb($max) . ' na fotku, naraz najviac '
            . MediaAkcie::MAX_NARAZ . ' fotiek a ' . Limity::mb($naraz) . ')</label><input id="f-fotky" data-pretiahnut data-zmensit'
            . ' data-max-subor="' . $max . '" data-max-naraz="' . ($naraz === PHP_INT_MAX ? 0 : $naraz) . '" data-strana="' . Limity::CIEL_STRANA . '"'
            . ' type="file" name="fotky[]" accept="image/jpeg,image/png,image/webp" multiple required></div>'
            . '<div class="pole"><label for="f-popis">Popis fotky (pre nevidiacich; pri viacerých fotkách sa dá každej upraviť neskôr)</label>'
            . '<input id="f-popis" type="text" name="popis" maxlength="200"></div>'
            . '<p class="male">Veľké fotky prehliadač pred odoslaním sám zmenší (dlhšia strana najviac ' . Limity::CIEL_STRANA
            . ' px), takže stačí vybrať originály z fotoaparátu. Server ich zmenší na šírky ' . implode(', ', Spracovanie::SIRKY)
            . ' px, otočí podľa fotoaparátu a odstráni údaje EXIF (aj GPS polohu); ostane len dátum a čas odfotenia. Originál sa neukladá.</p>'
            . '<div class="tlacidla"><button class="hlavne" type="submit">Nahrať</button> <a class="tlacidlo" href="' . $c . '?a=galeria">Galéria webu</a></div></form>';
        if ($fotky === []) {
            return $html . '<p>Zatiaľ nie sú nahraté žiadne fotky.</p>';
        }
        $html .= '<h2>Nahraté fotky (' . count($fotky) . ')</h2><table><thead><tr><th>Fotka</th><th>Popis</th><th>Veľkosti</th><th></th></tr></thead><tbody>';
        foreach ($fotky as $m) {
            $id = (int) $m['id'];
            $kde = $pouzitia[$id] ?? [];
            $html .= '<tr><td><img src="' . $c . '?a=media_subor&amp;f=' . Sablony::e(rawurlencode(Kniznica::nahladovy($m))) . '" alt="" width="160" loading="lazy"'
                . ' style="max-width:160px;height:auto"><br><span class="male">' . Sablony::e($m['povodne_meno']) . '</span>'
                . ($m['datum_fotenia'] !== null ? '<br><span class="male">Odfotené: ' . Sablony::e(date('j. n. Y H:i', (int) strtotime($m['datum_fotenia']))) . '</span>' : '') . '</td>'
                . '<td><form method="post" action="' . $c . '?a=fotka_upravit">' . Sablony::csrf($csrf) . '<input type="hidden" name="id" value="' . $id . '">'
                . '<input type="text" name="popis" maxlength="200" aria-label="Popis fotky" value="' . Sablony::e($m['popis']) . '"> <button type="submit">Uložiť</button></form>'
                . ($kde !== [] ? '<p class="male">Používa sa: ' . Sablony::e(implode(', ', $kde)) . '</p>' : '') . '</td>'
                . '<td class="male">' . Sablony::e(implode(', ', array_map(static fn (array $v): string => $v[0] . '×' . $v[1], $m['varianty']))) . '<br>'
                . Sablony::e(Kniznica::webCesta($m, Kniznica::SIRKA_CLANKU)) . '</td><td>'
                . ($kde === [] ? '<form method="post" action="' . $c . '?a=fotka_zmazat">' . Sablony::csrf($csrf) . '<input type="hidden" name="id" value="' . $id
                    . '"><button class="nebezpecne" type="submit">Zmazať</button></form>' : '')
                . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /**
     * @param array{id:int, stav:string, verzia:int, ma_koncept:bool, data:array<string, mixed>} $album
     * @param list<array<string, mixed>> $fotky
     * @param array<int, string> $chyby index fotky => chyba
     * @param array<string, string> $povolene cesta => popis (výber na pridanie)
     * @param array<string, string> $nahlady cesta => súbor náhľadu v knižnici
     */
    public static function galeria(string $cesta, string $csrf, array $album, array $fotky, array $chyby, array $povolene,
        array $nahlady, ?string $nahladUrl): string
    {
        $c = Sablony::e($cesta);
        $html = '';
        if ($nahladUrl !== null) {
            $html .= '<p class="sprava" role="status">Náhľad je pripravený: <a href="' . Sablony::e($nahladUrl)
                . '" target="_blank" rel="noopener">otvoriť náhľad</a> (nič sa nezverejnilo).</p>';
        }
        $html .= '<p class="info">Album „' . Sablony::e((string) ($album['data']['nazov'] ?? '')) . '“, stav: <span class="stav '
            . Sablony::e($album['stav']) . '">' . Sablony::e(SablonyNovinky::STAV[$album['stav']] ?? $album['stav']) . '</span>'
            . ($album['ma_koncept'] ? ' <span class="stav zmeny">neuverejnené zmeny</span>' : '')
            . '. Na úvode webu klubu sa ukáže prvých 5 fotiek.</p>';
        $html .= '<form class="editor" method="post" action="' . $c . '?a=galeria_uloz">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="verzia" value="' . (int) $album['verzia'] . '">'
            . '<table><thead><tr><th>Poradie</th><th>Fotka</th><th>Popis, titulok, výrez</th><th>Odobrať</th></tr></thead><tbody>';
        foreach (array_values($fotky) as $i => $f) {
            $subor = (string) ($f['subor'] ?? '');
            $n = 'fotky[' . $i . ']';
            $html .= '<tr' . (isset($chyby[$i]) ? ' class="ma-chybu"' : '') . '><td><input type="number" name="' . $n . '[poradie]" value="' . ($i + 1)
                . '" min="1" style="width:4.5rem" aria-label="Poradie"></td><td>'
                . (isset($nahlady[$subor]) ? '<img src="' . $c . '?a=media_subor&amp;f=' . Sablony::e(rawurlencode($nahlady[$subor])) . '" alt="" width="120" style="max-width:120px;height:auto"><br>' : '')
                . '<span class="male">' . Sablony::e($subor) . '</span><input type="hidden" name="' . $n . '[subor]" value="' . Sablony::e($subor) . '"></td>'
                . '<td><div class="pole"><input type="text" name="' . $n . '[popis]" maxlength="200" placeholder="Popis (pre nevidiacich)" aria-label="Popis" value="'
                . Sablony::e((string) ($f['popis'] ?? '')) . '"><input type="text" name="' . $n . '[titulok]" maxlength="120" placeholder="Titulok pod fotkou" aria-label="Titulok" value="'
                . Sablony::e((string) ($f['titulok'] ?? '')) . '"><input type="text" name="' . $n . '[vyrez]" maxlength="9" placeholder="Výrez, napr. 50% 35%" aria-label="Výrez" value="'
                . Sablony::e((string) ($f['vyrez'] ?? '')) . '"></div>'
                . (isset($chyby[$i]) ? '<p class="chyba-pola" role="alert">' . Sablony::e($chyby[$i]) . '</p>' : '') . '</td>'
                . '<td><label class="zaskrtnutie"><input type="checkbox" name="' . $n . '[odobrat]" value="1"> odobrať</label></td></tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<div class="pole"><label for="f-pridat">Pridať fotku z knižnice</label><select id="f-pridat" name="pridat"><option value="">— nepridávať —</option>';
        foreach ($povolene as $p => $popis) {
            $html .= '<option value="' . Sablony::e($p) . '">' . Sablony::e($popis) . '</option>';
        }
        $html .= '</select></div><p class="male">Výrez určuje, ktorá časť fotky ostane viditeľná v štvorcovom náhľade (vodorovne a zvisle v %).'
            . ' Nové fotky nahráte v časti <a href="' . $c . '?a=fotky">Fotky</a>.</p>'
            . '<div class="tlacidla"><button type="submit" name="krok" value="ulozit">Uložiť</button><button type="submit" name="krok" value="nahlad">Náhľad</button>'
            . '<button class="hlavne" type="submit" name="krok" value="zverejnit">Zverejniť</button></div></form>';
        if ($album['ma_koncept']) {
            $html .= '<div class="dalsie"><form method="post" action="' . $c . '?a=galeria_zahodit">' . Sablony::csrf($csrf)
                . '<button type="submit">Zahodiť neuverejnené zmeny</button></form></div>';
        }
        return $html;
    }

    /**
     * @param list<array<string, mixed>> $subory
     * @param array<int, list<string>> $pouzitia
     */
    public static function subory(string $cesta, string $csrf, array $subory, array $pouzitia): string
    {
        $c = Sablony::e($cesta);
        $max = intdiv((new Spracovanie())->maxBajtovSuboru, 1024 * 1024);
        $html = '<form class="editor" method="post" enctype="multipart/form-data" action="' . $c . '?a=subor_nahrat">' . Sablony::csrf($csrf)
            . '<div class="pole"><label for="f-nazov">Názov pre návštevníkov</label><input id="f-nazov" type="text" name="nazov" maxlength="120" required placeholder="Propozície 2026"></div>'
            . '<div class="pole"><label for="f-subor">Súbor PDF alebo GPX (najviac ' . $max . ' MB)</label>'
            . '<input id="f-subor" data-pretiahnut type="file" name="subor" accept=".pdf,.gpx,application/pdf,application/gpx+xml" required></div>'
            . '<div class="tlacidla"><button class="hlavne" type="submit">Nahrať</button></div></form>';
        if ($subory === []) {
            return $html . '<p>Zatiaľ nie sú nahraté žiadne súbory.</p>';
        }
        $html .= '<h2>Súbory (' . count($subory) . ')</h2><table><thead><tr><th>Názov</th><th>Adresa na webe klubu</th><th>Veľkosť</th><th></th></tr></thead><tbody>';
        foreach ($subory as $m) {
            $id = (int) $m['id'];
            $kde = $pouzitia[$id] ?? [];
            $html .= '<tr><td><form method="post" action="' . $c . '?a=subor_upravit">' . Sablony::csrf($csrf) . '<input type="hidden" name="id" value="' . $id . '">'
                . '<input type="text" name="popis" maxlength="120" required aria-label="Názov" value="' . Sablony::e($m['popis']) . '"> <button type="submit">Uložiť</button></form>'
                . '<span class="male">' . Sablony::e($m['povodne_meno']) . '</span></td>'
                . '<td><code>' . Sablony::e(Kniznica::webCesta($m)) . '</code> <a href="' . $c . '?a=media_subor&amp;f=' . Sablony::e(rawurlencode((string) $m['varianty'][0][2])) . '">stiahnuť</a>'
                . ($kde !== [] ? '<p class="male">Používa sa: ' . Sablony::e(implode(', ', $kde)) . '</p>' : '') . '</td>'
                . '<td class="male">' . Sablony::e(number_format($m['velkost'] / 1024, 0, ',', ' ')) . ' kB</td><td>'
                . ($kde === [] ? '<form method="post" action="' . $c . '?a=subor_zmazat">' . Sablony::csrf($csrf) . '<input type="hidden" name="id" value="' . $id
                    . '"><button class="nebezpecne" type="submit">Zmazať</button></form>' : '')
                . '</td></tr>';
        }
        return $html . '</tbody></table><p class="male">Súbory sa na web dostanú pri najbližšom zverejnení (článku, galérie alebo „Zverejniť web znova“).'
            . ' Odkaz na súbor vložíte do textu článku ako adresu <code>/media/subory/…</code> na webe klubu.</p>';
    }
}

<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Media\Kniznica;
use Cergovrun\Media\Limity;
use Cergovrun\Media\Spracovanie;
use Cergovrun\Obsah\GaleriaDatum;

/** HTML stránok Fotky, Galéria a Súbory (krok 6). Každá hodnota ide cez Sablony::e(), každý POST má CSRF. */
final class SablonyMedia
{
    /** Zoradenia pohľadu (prvé je predvolené) => text v ponuke. */
    public const ZORADENIE_FOTIEK = ['nahratie', 'najnovsie', 'najstarsie'];
    public const ZORADENIE_GALERIE = ['vlastne', 'najnovsie', 'najstarsie'];
    private const TEXT_ZORADENIA = [
        'nahratie' => 'podľa nahratia (najnovšie nahraté prvé)',
        'vlastne' => 'vlastné poradie (číslovanie, tak ako na webe)',
        'najnovsie' => 'podľa dátumu: najnovšie prvé',
        'najstarsie' => 'podľa dátumu: najstaršie prvé',
    ];

    /**
     * @param list<array<string, mixed>> $fotky už vyfiltrované a zoradené, každá s datum a datum_zdroj
     * @param array<int, list<string>> $pouzitia
     * @param array{rok: string, zoradit: string, roky: array<string, int>, celkom: int} $pohlad
     */
    public static function fotky(string $cesta, string $csrf, array $fotky, array $pouzitia,
        array $pohlad = ['rok' => '', 'zoradit' => 'nahratie', 'roky' => [], 'celkom' => -1]): string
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
        $celkom = $pohlad['celkom'] < 0 ? count($fotky) : $pohlad['celkom'];
        if ($celkom === 0) {
            return $html . '<p>Zatiaľ nie sú nahraté žiadne fotky.</p>';
        }
        $html .= '<h2>Nahraté fotky (' . (count($fotky) === $celkom ? (string) $celkom : count($fotky) . ' z ' . $celkom) . ')</h2>'
            . self::filter($c, 'fotky', $pohlad, self::ZORADENIE_FOTIEK);
        if ($fotky === []) {
            return $html . '<p>Tomuto filtru nevyhovuje žiadna fotka.</p>';
        }
        $html .= '<table><thead><tr><th>Fotka</th><th>Popis</th><th>Veľkosti</th><th></th></tr></thead><tbody>';
        foreach ($fotky as $m) {
            $id = (int) $m['id'];
            $kde = $pouzitia[$id] ?? [];
            $html .= '<tr><td><img src="' . $c . '?a=media_subor&amp;f=' . Sablony::e(rawurlencode(Kniznica::nahladovy($m))) . '" alt="" width="160" loading="lazy"'
                . ' style="max-width:160px;height:auto"><br><span class="male">' . Sablony::e($m['povodne_meno']) . '</span>'
                . '<br>' . self::stitokDatumu($m['datum'] ?? null, $m['datum_zdroj'] ?? null) . '</td>'
                . '<td><form method="post" action="' . $c . '?a=fotka_upravit">' . Sablony::csrf($csrf) . '<input type="hidden" name="id" value="' . $id . '">'
                . '<div class="pole"><input type="text" name="popis" maxlength="200" aria-label="Popis fotky" value="' . Sablony::e($m['popis']) . '">'
                . '<label class="male" for="f-datum-' . $id . '">Dátum fotenia (prázdne = neznámy, použije sa dátum nahratia)</label>'
                . '<input id="f-datum-' . $id . '" type="date" name="datum" value="' . Sablony::e($m['datum_fotenia'] !== null ? substr($m['datum_fotenia'], 0, 10) : '') . '">'
                . '<div><button type="submit">Uložiť</button></div></div></form>'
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
     * @param list<array<string, mixed>> $fotky v poradí albumu (kľúč riadku vo formulári = pôvodná pozícia, tá sa nikdy nemení)
     * @param array<int, string> $chyby index fotky => chyba
     * @param array<string, string> $povolene cesta => popis (výber na pridanie)
     * @param array<string, string> $nahlady cesta => súbor náhľadu v knižnici
     * @param array<int, array{datum: ?string, zdroj: ?string}> $datumy výsledný dátum každej fotky (index ako v $fotky)
     * @param array{rok: string, zoradit: string, roky: array<string, int>} $pohlad
     */
    public static function galeria(string $cesta, string $csrf, array $album, array $fotky, array $chyby, array $povolene,
        array $nahlady, ?string $nahladUrl, array $datumy = [], string $datumAlbumu = '',
        array $pohlad = ['rok' => '', 'zoradit' => 'vlastne', 'roky' => []]): string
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
        $fotky = array_values($fotky);
        $pohlad['celkom'] = count($fotky);
        $html .= self::filter($c, 'galeria', $pohlad, self::ZORADENIE_GALERIE)
            . '<p class="male">Filter a zoradenie menia len to, čo vidíte; na webe ostáva vlastné poradie podľa čísel v stĺpci Poradie.'
            . ' Neuložené úpravy pred zmenou zobrazenia najprv uložte.</p>';
        $html .= '<form class="editor" id="f-editor" method="post" action="' . $c . '?a=galeria_uloz">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="verzia" value="' . (int) $album['verzia'] . '">'
            . '<div class="pole"><label for="f-datum-albumu">Dátum albumu (použije sa pri fotkách, ktorých dátum fotenia nie je známy)</label>'
            . '<input id="f-datum-albumu" type="date" name="datum_albumu" value="' . Sablony::e($datumAlbumu) . '"></div>'
            . '<table><thead><tr><th>Poradie</th><th>Fotka</th><th>Popis, titulok, výrez, dátum</th><th>Odobrať</th></tr></thead><tbody>';
        // Všetky riadky sa vždy odošlú (aj skryté filtrom), s pôvodným kľúčom, takže uloženie z filtrovaného
        // alebo zoradeného zobrazenia nič nestratí ani nepreusporiada.
        $dat = array_map(static fn (int $i): ?string => $datumy[$i]['datum'] ?? null, array_keys($fotky));
        $poradie = $pohlad['zoradit'] === 'vlastne' ? array_keys($fotky) : GaleriaDatum::poradie($dat, $pohlad['zoradit']);
        foreach ($poradie as $i) {
            $f = $fotky[$i];
            $subor = (string) ($f['subor'] ?? '');
            $n = 'fotky[' . $i . ']';
            $skryta = !GaleriaDatum::vyhovuje($dat[$i], $pohlad['rok']);
            $html .= '<tr' . (isset($chyby[$i]) ? ' class="ma-chybu"' : '') . ($skryta ? ' hidden' : '') . '><td><input type="number" name="' . $n . '[poradie]" value="' . ($i + 1)
                . '" min="1" style="width:4.5rem" aria-label="Poradie"></td><td>'
                . (isset($nahlady[$subor]) ? '<img src="' . $c . '?a=media_subor&amp;f=' . Sablony::e(rawurlencode($nahlady[$subor])) . '" alt="" width="120" style="max-width:120px;height:auto"><br>' : '')
                . '<span class="male">' . Sablony::e($subor) . '</span><input type="hidden" name="' . $n . '[subor]" value="' . Sablony::e($subor) . '"></td>'
                . '<td><div class="pole"><input type="text" name="' . $n . '[popis]" maxlength="200" placeholder="Popis (pre nevidiacich)" aria-label="Popis" value="'
                . Sablony::e((string) ($f['popis'] ?? '')) . '"><input type="text" name="' . $n . '[titulok]" maxlength="120" placeholder="Titulok pod fotkou" aria-label="Titulok" value="'
                . Sablony::e((string) ($f['titulok'] ?? '')) . '"><input type="text" name="' . $n . '[vyrez]" maxlength="9" placeholder="Výrez, napr. 50% 35%" aria-label="Výrez" value="'
                . Sablony::e((string) ($f['vyrez'] ?? '')) . '">'
                . '<p class="male">' . self::stitokDatumu($dat[$i], $datumy[$i]['zdroj'] ?? null) . '</p>'
                . '<label class="male" for="f-dr-' . $i . '">Ručný dátum fotky (prázdne = automaticky)</label>'
                . '<input id="f-dr-' . $i . '" type="date" name="' . $n . '[datum_rucne]" value="' . Sablony::e(substr((string) ($f['datum_rucne'] ?? ''), 0, 10)) . '"></div>'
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
            . '</form>';
        $lista = (new Lista('Galéria', ['f-editor']))->kroky('f-editor', 'Uložiť')->neulozene($chyby !== [])
            ->stav('<span class="stav ' . Sablony::e($album['stav']) . '">' . Sablony::e(SablonyNovinky::STAV[$album['stav']] ?? $album['stav']) . '</span>'
                . ($album['ma_koncept'] ? ' <span class="stav zmeny">neuverejnené zmeny</span>' : ''));
        if ($album['ma_koncept']) {
            $lista->dalsie('<form method="post" action="' . $c . '?a=galeria_zahodit">' . Sablony::csrf($csrf)
                . '<button type="submit">Zahodiť neuverejnené zmeny</button></form>');
        }
        if ($nahladUrl !== null) {
            $lista->odkaz('Otvoriť náhľad', $nahladUrl, true);
        }
        $lista->odkaz('Fotky (knižnica)', $cesta . '?a=fotky');
        return $lista->obal($html);
    }

    /** Text o dátume fotky: dátum a odkiaľ je, alebo výrazné „bez dátumu“. Vstup je už neškodný (dátum z DB alebo overený). */
    private static function stitokDatumu(?string $datum, ?string $zdroj): string
    {
        if ($datum === null || !GaleriaDatum::platny($datum)) {
            return '<span class="stav zmeny">Bez dátumu</span> <span class="male">nezaradí sa do filtra podľa roka</span>';
        }
        $text = 'Dátum: ' . Sablony::e(GaleriaDatum::sk($datum)) . ' <span class="male">(' . Sablony::e(GaleriaDatum::ZDROJE[$zdroj ?? ''] ?? '') . ')</span>';
        return $zdroj === 'nahratie' || $zdroj === 'album' ? '<span class="male">' . $text . '</span> <span class="stav zmeny">dátum fotenia neznámy</span>' : '<span class="male">' . $text . '</span>';
    }

    /**
     * Filter roka a zoradenie (GET formulár, nič nemení).
     * @param array{rok: string, zoradit: string, roky: array<string, int>, celkom?: int} $pohlad
     * @param list<string> $zoradenia
     */
    private static function filter(string $c, string $akcia, array $pohlad, array $zoradenia): string
    {
        $rok = '<option value=""' . ($pohlad['rok'] === '' ? ' selected' : '') . '>všetky roky</option>';
        foreach ($pohlad['roky'] as $r => $pocet) {
            $rok .= '<option value="' . Sablony::e((string) $r) . '"' . ((string) $r === $pohlad['rok'] ? ' selected' : '') . '>'
                . ($r === 'bez' ? 'bez dátumu' : Sablony::e((string) $r)) . ' (' . $pocet . ')</option>';
        }
        $zor = '';
        foreach ($zoradenia as $z) {
            $zor .= '<option value="' . $z . '"' . ($z === $pohlad['zoradit'] ? ' selected' : '') . '>' . Sablony::e(self::TEXT_ZORADENIA[$z]) . '</option>';
        }
        $zmenene = $pohlad['rok'] !== '' || $pohlad['zoradit'] !== $zoradenia[0];
        return '<form class="listy" method="get" action="' . $c . '" role="search" aria-label="Filter a zoradenie fotiek">'
            . '<input type="hidden" name="a" value="' . $akcia . '">'
            . '<label>Rok <select name="rok">' . $rok . '</select></label>'
            . '<label>Zoradenie <select name="zoradit">' . $zor . '</select></label>'
            . '<button type="submit">Zobraziť</button>'
            . ($zmenene ? ' <a href="' . $c . '?a=' . $akcia . '">Zrušiť filter</a>' : '') . '</form>';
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
            . ' Odkaz na súbor vložíte do textu (články, Stránky, bloky vlastných stránok) tlačidlom <b>Odkaz na súbor</b> nad textovým poľom; na webe klubu je súbor na adrese <code>/media/subory/…</code>.</p>';
    }
}

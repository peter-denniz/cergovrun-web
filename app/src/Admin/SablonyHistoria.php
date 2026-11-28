<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Obsah\Historia;
use DateTimeImmutable;
use DateTimeZone;

/**
 * HTML obrazoviek História zmien a Zálohy (krok 9). Pravidlá ako v SablonyNovinky: každá hodnota cez Sablony::e(),
 * každý POST formulár so Sablony::csrf(), adresy z $cesta a pevného ?a=<akcia>.
 */
final class SablonyHistoria
{
    public const STAV = ['koncept' => 'koncept', 'zverejnene' => 'zverejnené'];

    /**
     * @param list<array<string, mixed>> $zaznamy z Historia::zoznam()
     */
    public static function zoznam(string $cesta, string $csrf, array $zaznamy, ?int $polozka, string $typ): string
    {
        $moznosti = '<option value="">Všetko</option>';
        foreach (Historia::TYPY as $k => $nazov) {
            $moznosti .= '<option value="' . Sablony::e($k) . '"' . ($k === $typ ? ' selected' : '') . '>' . Sablony::e($nazov) . '</option>';
        }
        $h = '<div class="listy"><form class="hladanie" method="get" action="' . Sablony::e($cesta) . '">'
            . '<input type="hidden" name="a" value="historia">'
            . ($polozka !== null ? '<input type="hidden" name="polozka" value="' . $polozka . '">' : '')
            . '<label>Čo <select name="typ">' . $moznosti . '</select></label>'
            . '<button type="submit">Filtrovať</button></form>'
            . ($polozka !== null || $typ !== '' ? '<a class="tlacidlo" href="' . Sablony::e($cesta) . '?a=historia">Zobraziť všetko</a>' : '')
            . '</div>'
            . '<p class="male">Vrátiť = položka dostane stav, aký mala <b>pred</b> zvolenou zmenou. Aj vrátenie sa zapíše do histórie, takže sa dá'
            . ' vrátiť späť. Web sa po vrátení zverejní znova. História sa uchováva 1 rok.</p>';
        if ($zaznamy === []) {
            return $h . '<p class="prazdne">Zatiaľ tu nie je žiadna zmena.</p>';
        }
        $riadky = '';
        foreach ($zaznamy as $z) {
            $riadky .= '<tr>'
                . '<td>' . Sablony::e(self::cas((string) $z['kedy'])) . '</td>'
                . '<td>' . Sablony::e($z['kto'] !== '' ? (string) $z['kto'] : '—') . '</td>'
                . '<td>' . Sablony::e(Historia::TYPY[$z['typ']] ?? (string) $z['typ']) . ': <a href="' . Sablony::e($cesta) . '?a=historia&amp;polozka='
                . (int) $z['polozka_id'] . '" title="Len zmeny tejto položky">' . Sablony::e((string) $z['nazov']) . '</a>'
                . (!$z['existuje'] ? ' <span class="stav zmeny">zmazané</span>' : '') . '</td>'
                . '<td>' . Sablony::e(Historia::AKCIE[$z['akcia']] ?? (string) $z['akcia']) . '</td>'
                . '<td>' . Sablony::e($z['ma_pred'] ? (self::STAV[$z['stav_pred']] ?? (string) $z['stav_pred']) : 'neexistovala') . '</td>'
                . '<td><a href="' . Sablony::e($cesta) . '?a=historia_detail&amp;id=' . (int) $z['id'] . '">Detail</a> '
                . ($z['ma_pred'] ? self::vratit($cesta, $csrf, (int) $z['id'], (int) $z['verzia']) : '') . '</td>'
                . '</tr>';
        }
        return $h . '<table class="zoznam"><thead><tr><th>Kedy</th><th>Kto</th><th>Položka</th><th>Zmena</th><th>Stav pred zmenou</th><th></th></tr></thead><tbody>'
            . $riadky . '</tbody></table>';
    }

    /** @param array<string, mixed> $z z Historia::najdi() */
    public static function detail(string $cesta, string $csrf, array $z): string
    {
        $teraz = $z['teraz'];
        $h = '<p><a href="' . Sablony::e($cesta) . '?a=historia&amp;polozka=' . (int) $z['polozka_id'] . '">← Zmeny tejto položky</a>'
            . ($teraz !== null ? ' · <a href="' . Sablony::e($cesta . self::odkazPolozky((string) $z['typ'], (int) $z['polozka_id'])) . '">Otvoriť položku</a>' : '')
            . '</p><dl class="udaje">'
            . '<dt>Kedy</dt><dd>' . Sablony::e(self::cas((string) $z['kedy'])) . '</dd>'
            . '<dt>Zmena</dt><dd>' . Sablony::e(Historia::AKCIE[$z['akcia']] ?? (string) $z['akcia']) . '</dd>'
            . '<dt>Položka</dt><dd>' . Sablony::e((Historia::TYPY[$z['typ']] ?? (string) $z['typ']) . ': ' . $z['nazov']) . '</dd>'
            . '<dt>Teraz</dt><dd>' . Sablony::e($teraz === null ? 'neexistuje (zmazaná)' : (self::STAV[$teraz['stav']] ?? (string) $teraz['stav'])
                . ($teraz['koncept'] !== null ? ', s neuverejnenými zmenami' : '')) . '</dd></dl>';
        if ($z['pred'] === null) {
            return $h . '<p>Pred touto zmenou položka neexistovala (bola vytvorená), nie je čo vrátiť.</p>';
        }
        $pred = $z['pred'];
        $h .= '<h2>Stav pred zmenou: ' . Sablony::e(self::STAV[$pred['stav'] ?? ''] ?? (string) ($pred['stav'] ?? '')) . '</h2>'
            . self::vratit($cesta, $csrf, (int) $z['id'], $teraz === null ? 0 : (int) $teraz['verzia'], true);
        $casti = ['data' => 'Na webe (zverejnená verzia)', 'koncept' => 'Neuverejnené zmeny', 'data_en' => 'Anglická verzia', 'koncept_en' => 'Neuverejnené anglické zmeny'];
        foreach ($casti as $k => $nadpis) {
            if (!is_string($pred[$k] ?? null)) {
                continue;
            }
            $rovnake = $teraz !== null && ($teraz[$k] ?? null) === $pred[$k];
            $h .= '<details' . ($k === 'data' ? ' open' : '') . '><summary>' . Sablony::e($nadpis) . ($rovnake ? ' – rovnaké ako teraz' : ' – iné ako teraz')
                . '</summary><pre class="json">' . Sablony::e(self::pekne($pred[$k])) . '</pre></details>';
        }
        return $h;
    }

    /**
     * @param list<array{meno:string, kedy:string, velkost:int}> $zalohy
     */
    public static function zalohy(string $cesta, string $csrf, array $zalohy, bool $smieStiahnut, int $dni): string
    {
        $h = '<p>Záloha = celá databáza (obsah, používatelia, história, Výzvy) a všetky nahraté fotky a súbory v jednom súbore .tar.'
            . ' Každú noc sa robí sama (cron na serveri), staršie ako ' . $dni . ' dní sa zmažú. Okrem toho má zálohy aj Websupport.</p>'
            . '<form method="post" action="' . Sablony::e($cesta) . '?a=zaloha_vytvor">' . Sablony::csrf($csrf)
            . '<button class="hlavne" type="submit">Zálohovať teraz</button></form>';
        if (!$smieStiahnut) {
            $h .= '<p class="male">Stiahnuť zálohu môže len hlavný admin (záloha obsahuje aj údaje o účtoch).</p>';
        }
        if ($zalohy === []) {
            return $h . '<p class="prazdne">Zatiaľ tu nie je žiadna záloha.</p>';
        }
        $riadky = '';
        foreach ($zalohy as $z) {
            $riadky .= '<tr><td>' . Sablony::e(self::cas($z['kedy'])) . '</td><td>' . Sablony::e(self::velkost($z['velkost'])) . '</td><td>'
                . ($smieStiahnut ? '<a href="' . Sablony::e($cesta) . '?a=zaloha_stiahnut&amp;f=' . Sablony::e(rawurlencode($z['meno'])) . '">Stiahnuť</a>' : '')
                . '</td></tr>';
        }
        return $h . '<table class="zoznam"><thead><tr><th>Kedy</th><th>Veľkosť</th><th></th></tr></thead><tbody>' . $riadky . '</tbody></table>';
    }

    public static function odkazPolozky(string $typ, int $id): string
    {
        return match ($typ) {
            'novinka' => '?a=novinka&id=' . $id,
            'pretek' => '?a=pretek&id=' . $id,
            'album' => '?a=galeria',
            'stranka' => '?a=stranka&id=' . $id,
            'vlastna' => '?a=vlastna&id=' . $id,
            default => '?a=historia&polozka=' . $id,
        };
    }

    private static function vratit(string $cesta, string $csrf, int $hid, int $verzia, bool $velke = false): string
    {
        return '<form method="post" action="' . Sablony::e($cesta) . '?a=historia_vrat">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="id" value="' . $hid . '"><input type="hidden" name="verzia" value="' . $verzia . '">'
            . '<button type="submit"' . ($velke ? ' class="hlavne"' : '') . ' title="Obnoví stav pred touto zmenou a zverejní web znova">Vrátiť</button></form>';
    }

    /** UTC z DB → miestny čas. */
    private static function cas(string $utc): string
    {
        if ($utc === '') {
            return '';
        }
        $d = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        return $d->setTimezone(new DateTimeZone('Europe/Bratislava'))->format('j. n. Y H:i');
    }

    private static function velkost(int $b): string
    {
        return $b >= 1048576 ? number_format($b / 1048576, 1, ',', ' ') . ' MB' : number_format(max(1, intdiv($b, 1024)), 0, ',', ' ') . ' kB';
    }

    private static function pekne(string $json): string
    {
        $d = json_decode($json, true);
        return $d === null ? $json : (string) json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

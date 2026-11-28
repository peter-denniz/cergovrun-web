<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/**
 * HTML obrazoviek Noviniek: zoznam článkov. Editor je v SablonaClanku.
 * Pravidlo pre všetky šablóny: každá hodnota z DB, formulára alebo URL ide cez Sablony::e(),
 * každý POST formulár má Sablony::csrf(), adresy sa skladajú z $cesta a pevného ?a=<akcia>.
 */
final class SablonyNovinky
{
    public const STAV = ['koncept' => 'Koncept', 'zverejnene' => 'Zverejnené'];

    /**
     * @param list<array{id:int, stav:string, ma_koncept:bool, nazov:string, datum:string, kategoria:string, ukazka:bool, upravene:string, upravil:string}> $zoznam
     */
    public static function zoznam(string $cesta, string $csrf, array $zoznam, string $hladat, string $stav): string
    {
        $moznosti = '<option value="">Všetky</option>';
        foreach (self::STAV as $kluc => $nazov) {
            $moznosti .= '<option value="' . Sablony::e($kluc) . '"' . ($kluc === $stav ? ' selected' : '') . '>'
                . Sablony::e($nazov) . '</option>';
        }
        $h = '<div class="listy">'
            . '<a class="tlacidlo hlavne" href="' . Sablony::e($cesta) . '?a=novinka">+ Nový článok</a>'
            . '<form class="hladanie" method="get" action="' . Sablony::e($cesta) . '">'
            . '<input type="hidden" name="a" value="novinky">'
            . '<label>Hľadať <input type="search" name="q" value="' . Sablony::e($hladat) . '"></label>'
            . '<label>Stav <select name="stav">' . $moznosti . '</select></label>'
            . '<button type="submit">Filtrovať</button></form>'
            . '<form method="post" action="' . Sablony::e($cesta) . '?a=zverejnit_web">' . Sablony::csrf($csrf)
            . '<button type="submit" title="Znova vygeneruje web zo všetkých zverejnených článkov">Zverejniť web znova</button></form>'
            . '</div>';

        if ($zoznam === []) {
            return $h . '<p class="prazdne">' . ($hladat !== '' || $stav !== '' ? 'Nič sa nenašlo.' : 'Zatiaľ tu nie je žiadny článok.') . '</p>';
        }
        $riadky = '';
        foreach ($zoznam as $c) {
            $stavText = self::STAV[$c['stav']] ?? $c['stav'];
            $znacka = '<span class="stav ' . Sablony::e($c['stav']) . '">' . Sablony::e($stavText) . '</span>'
                . ($c['ma_koncept'] ? ' <span class="stav zmeny">neuverejnené zmeny</span>' : '')
                . ($c['ukazka'] ? ' <span class="stav ukazka">ukážka</span>' : '');
            $riadky .= '<tr>'
                . '<td><a href="' . Sablony::e($cesta) . '?a=novinka&amp;id=' . (int) $c['id'] . '">'
                . Sablony::e($c['nazov'] !== '' ? $c['nazov'] : '(bez nadpisu)') . '</a></td>'
                . '<td>' . Sablony::e(self::datum($c['datum'])) . '</td>'
                . '<td>' . Sablony::e($c['kategoria']) . '</td>'
                . '<td>' . $znacka . '</td>'
                . '<td class="male">' . Sablony::e(self::datum(substr($c['upravene'], 0, 10))) . ($c['upravil'] !== '' ? ' · ' . Sablony::e($c['upravil']) : '') . '</td>'
                . '</tr>';
        }
        return $h . '<table class="zoznam"><thead><tr><th>Nadpis</th><th>Dátum</th><th>Kategória</th><th>Stav</th><th>Upravené</th></tr></thead><tbody>'
            . $riadky . '</tbody></table>'
            . '<p class="male">Poradie na webe je podľa dátumu (najnovšie prvé, ukážkové na konci).</p>';
    }

    /** 2026-10-24 → 24. 10. 2026; prázdny dátum = „bez dátumu“. */
    public static function datum(string $datum): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $datum, $m)) {
            return $datum === '' ? 'bez dátumu' : $datum;
        }
        return (int) $m[3] . '. ' . (int) $m[2] . '. ' . $m[1];
    }
}

<?php
declare(strict_types=1);

namespace Cergovrun\Generator;

use Cergovrun\Obsah\CistenieHtml;

/**
 * Názov a text výzvy Behaj Čergov z DB (krok 8) vložené do hotového statického HTML pri zverejnení.
 *
 * Čistá funkcia bez DB. Mení len existujúce miesta v šablónach Výziev, ich kód ani šablóny sa nemenia:
 *  - upútavka `#challenge` na úvode klubu: nadpis `<h2>` a odsek `<p>` vedľa štítku „Výzva Behaj Čergov“,
 *  - nadpis `<h1 id="vh">` a text `<div id="vText">` na stránke `vyzvy/` (miesto pre text pridala session Výziev).
 * Každá zámena je presná (jedna zhoda), inak sa stránka nezmení. Text sa vkladá až do hotového HTML (nikdy cez
 * Sablona::dopln, takže `{{…}}` v ňom nič nerobí), nadpis cez Py::escape, text cez CistenieHtml (podruhé, pre istotu).
 * Prázdny názov alebo text nechá pôvodný text zo šablóny. Bez aktívnej výzvy sa táto trieda nevolá a výstup je
 * bajtovo ako zo zostav.py.
 */
final class Vyzva
{
    private const SEKCIA = '<section class="band wrap" id="challenge">';

    /** @param array{nazov:string, text:string} $vyzva */
    public static function dopln(string $html, array $vyzva): string
    {
        $nazov = trim($vyzva['nazov']);
        $text = CistenieHtml::cisti($vyzva['text'], CistenieHtml::ZNACKY, false);
        if ($nazov === '' && $text === '') {
            return $html;
        }
        return self::text(self::stranka(self::uputavka($html, $nazov, $text), $nazov), $text);
    }

    private static function uputavka(string $html, string $nazov, string $text): string
    {
        $zac = strpos($html, self::SEKCIA);
        $kon = $zac === false ? false : strpos($html, '</section>', $zac);
        if ($zac === false || $kon === false) {
            return $html;
        }
        $sekcia = substr($html, $zac, $kon - $zac);
        $nova = preg_replace_callback(
            '~(<span class="lab">[^<]*</span>\s*<h2>)([^<]*)(</h2>\s*)(<p>[^<]*</p>)~u',
            static fn (array $m): string => $m[1] . ($nazov !== '' ? Py::escape($nazov) : $m[2]) . $m[3] . ($text !== '' ? $text : $m[4]),
            $sekcia,
            2,
            $pocet
        );
        if ($nova === null || $pocet !== 1) {
            return $html;
        }
        return substr($html, 0, $zac) . $nova . substr($html, $kon);
    }

    private static function stranka(string $html, string $nazov): string
    {
        if ($nazov === '') {
            return $html;
        }
        $nova = preg_replace_callback(
            '~(<h1 id="vh" class="h2">)[^<]*(</h1>)~u',
            static fn (array $m): string => $m[1] . Py::escape($nazov) . $m[2],
            $html,
            2,
            $pocet
        );
        return $nova === null || $pocet !== 1 ? $html : $nova;
    }

    /** Text výzvy do `<div class="vtext" id="vText">` na stránke vyzvy/ (čistý text nemá div, takže prvé `</div>` je koniec). */
    private static function text(string $html, string $text): string
    {
        if ($text === '') {
            return $html;
        }
        $nova = preg_replace_callback(
            '~(<div class="vtext" id="vText">).*?(</div>)~su',
            static fn (array $m): string => $m[1] . $text . $m[2],
            $html,
            2,
            $pocet
        );
        return $nova === null || $pocet !== 1 ? $html : $nova;
    }
}

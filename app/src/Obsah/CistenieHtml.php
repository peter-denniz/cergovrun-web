<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Čistenie HTML z editora článku (zadanie: „text z editora sa na serveri čistí podľa povolených značiek“).
 * Povolené značky sú tie, ktoré už používajú data/novinky.json, plus h3/strong/em/br. Atribúty len href pri <a>
 * (http, https, mailto, media/subory/<súbor> z knižnice, kotva #id). Nepovolená značka sa rozbalí (text ostane), script/style/iframe… sa zahodia aj s obsahom,
 * div sa zmení na p. Výstup serializuje vlastný kód (saveHTML by kódoval diakritiku na entity), takže čisté HTML
 * z data/novinky.json prejde bajtovo bez zmeny.
 */
final class CistenieHtml
{
    public const ZNACKY = ['p', 'h2', 'h3', 'ul', 'ol', 'li', 'b', 'strong', 'i', 'em', 'a', 'br'];

    /** Značky, ktorých obsah sa zahodí celý. */
    private const ZAHODIT = ['script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript', 'svg', 'math',
        'textarea', 'select', 'button', 'form', 'input', 'head', 'title', 'meta', 'link', 'base', 'frame', 'frameset'];

    private const PRAZDNE = ['br'];

    /** Značky textu bloku vlastnej stránky (úprava 8): odseky, tučné, kurzíva, odkaz, zoznam; bez nadpisov. */
    public const ZNACKY_BLOKU = ['p', 'ul', 'ol', 'li', 'b', 'strong', 'i', 'em', 'a', 'br'];

    /** @param list<string> $znacky povolené značky (predvolene značky článku) */
    public static function cisti(string $html, array $znacky = self::ZNACKY, bool $kotvy = true): string
    {
        if (trim($html) === '') {
            return '';
        }
        $dom = new DOMDocument('1.0', 'UTF-8');
        $stare = libxml_use_internal_errors(true);
        // Prefix s kódovaním a obal: libxml inak číta ako Latin-1 a pridá html/body.
        $dom->loadHTML('<?xml encoding="UTF-8"?><div id="cistenie-koren">' . $html . '</div>',
            LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($stare);
        $koren = $dom->getElementById('cistenie-koren');
        if ($koren === null) {
            return '';
        }
        return self::deti($koren, $znacky, $kotvy);
    }

    /** @param list<string> $znacky */
    private static function deti(DOMNode $uzol, array $znacky, bool $kotvy): string
    {
        $von = '';
        foreach ($uzol->childNodes as $dieta) {
            $von .= self::uzol($dieta, $znacky, $kotvy);
        }
        return $von;
    }

    /** @param list<string> $znacky */
    private static function uzol(DOMNode $uzol, array $znacky, bool $kotvy): string
    {
        if ($uzol instanceof DOMText) {
            return htmlspecialchars($uzol->data, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }
        if (!$uzol instanceof DOMElement) {
            return ''; // komentáre, spracovacie inštrukcie
        }
        $znacka = strtolower($uzol->tagName);
        if (in_array($znacka, self::ZAHODIT, true)) {
            return '';
        }
        if ($znacka === 'div' && in_array('p', $znacky, true)) {
            $znacka = 'p';
        }
        if (!in_array($znacka, $znacky, true)) {
            return self::deti($uzol, $znacky, $kotvy);
        }
        $atributy = '';
        if ($znacka === 'a') {
            $href = self::odkaz($uzol->getAttribute('href'), $kotvy);
            if ($href === null) {
                return self::deti($uzol, $znacky, $kotvy);
            }
            $atributy = ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '"';
        }
        if (in_array($znacka, self::PRAZDNE, true)) {
            return '<' . $znacka . '>';
        }
        return '<' . $znacka . $atributy . '>' . self::deti($uzol, $znacky, $kotvy) . '</' . $znacka . '>';
    }

    /**
     * Povolený odkaz alebo null: http(s), mailto, súbor z knižnice médií `media/subory/<súbor>` (generátor ho na webe prepíše
     * na adresu webu klubu) a kotva `#id` na tej istej stránke (len ak $kotvy; v článkoch novinky kotvu používa smerovanie).
     */
    public static function odkaz(string $href, bool $kotvy = true): ?string
    {
        $href = trim($href);
        if ($href === '' || preg_match('/[\x00-\x20\x7f]/', $href)) {
            return null;
        }
        if (preg_match('~^(https?://[^/?#\s]+|mailto:[^\s]+)~i', $href)) {
            return $href;
        }
        if (preg_match('~^media/subory/[A-Za-z0-9][A-Za-z0-9._-]{0,119}$~D', $href) && !str_contains($href, '..')) {
            return $href;
        }
        return $kotvy && preg_match('~^#[A-Za-z][A-Za-z0-9_-]{0,63}$~D', $href) ? $href : null;
    }
}

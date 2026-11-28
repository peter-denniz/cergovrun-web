<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Cergovrun\Generator\NovyPretek;
use Cergovrun\Generator\Vzhlad;
use Cergovrun\Generator\VlastnaStranka;

/**
 * Formulár vlastnej stránky z blokov (úprava 8): nadpis, úvodný text a bloky (nadpis, text, obrázok s alt, odkaz, súbor).
 * Overuje na serveri: dĺžky, text bloku čistí CistenieHtml (len odseky, tučné, kurzíva, odkaz http/https/mailto, zoznam),
 * odkaz ako vlastný odkaz v menu (http/https alebo cesta na webe, nie javascript:), obrázok a súbor len z knižnice.
 */
final class VlastnaFormular
{
    public const MAX_BLOKOV = 30;
    public const MAX = ['nazov' => 120, 'uvod' => 600, 'nadpis' => 120, 'text' => 8000, 'alt' => 200, 'odkaz_text' => 80, 'subor_text' => 80];

    /**
     * Model formulára z uložených dát. @param array<string, mixed> $data
     * @return array{nazov:string, uvod:string, bloky:list<array<string, string>>}
     */
    public static function model(array $data): array
    {
        $bloky = [];
        foreach (is_array($data['bloky'] ?? null) ? $data['bloky'] : [] as $b) {
            $bloky[] = self::blok(is_array($b) ? $b : []);
        }
        return ['nazov' => is_string($data['nazov'] ?? null) ? $data['nazov'] : '', 'uvod' => is_string($data['uvod'] ?? null) ? $data['uvod'] : '',
            'bloky' => $bloky];
    }

    /**
     * Model z odoslaného formulára (bez overenia, na znovuzobrazenie a zmenu poradia).
     * @param array<string, mixed> $post
     * @return array{nazov:string, uvod:string, bloky:list<array<string, string>>}
     */
    public static function zPostu(array $post): array
    {
        $bloky = [];
        foreach (is_array($post['b'] ?? null) ? array_values($post['b']) : [] as $b) {
            if (count($bloky) < self::MAX_BLOKOV + 1) {
                $bloky[] = self::blok(is_array($b) ? $b : []);
            }
        }
        $t = static fn (string $k): string => is_string($post[$k] ?? null) ? $post[$k] : '';
        return ['nazov' => $t('nazov'), 'uvod' => $t('uvod'), 'bloky' => $bloky];
    }

    /**
     * Overí model a vráti [dáta na uloženie alebo null, chyby]. Chyby: 'nazov', 'uvod', 'bloky', "<i>.<pole>" (i od 0).
     * $obrazky a $subory = [cesta v knižnici => popis]; prázdny alt / text súboru doplní popis z knižnice.
     * @param array{nazov:string, uvod:string, bloky:list<array<string, string>>} $m
     * @param array<string, string> $obrazky
     * @param array<string, string> $subory
     * @return array{0: array{nazov:string, uvod:string, bloky:list<array<string, string>>}|null, 1: array<string, string>}
     */
    public static function over(array $m, array $obrazky, array $subory): array
    {
        $chyby = [];
        $nazov = trim($m['nazov']);
        if ($nazov === '' || mb_strlen($nazov) > self::MAX['nazov']) {
            $chyby['nazov'] = 'Zadajte nadpis stránky (najviac ' . self::MAX['nazov'] . ' znakov).';
        }
        $uvod = trim($m['uvod']);
        if (mb_strlen($uvod) > self::MAX['uvod']) {
            $chyby['uvod'] = 'Úvodný text môže mať najviac ' . self::MAX['uvod'] . ' znakov.';
        }
        $bloky = [];
        foreach ($m['bloky'] as $i => $b) {
            $b = array_map('trim', $b);
            foreach (['nadpis', 'alt', 'odkaz_text', 'subor_text'] as $k) {
                if (mb_strlen($b[$k]) > self::MAX[$k]) {
                    $chyby["{$i}.{$k}"] = 'Najviac ' . self::MAX[$k] . ' znakov.';
                }
            }
            if (strlen($b['text']) > self::MAX['text']) {
                $chyby["{$i}.text"] = 'Text bloku je príliš dlhý (najviac ' . self::MAX['text'] . ' znakov).';
            }
            $b['text'] = self::text($b['text']);
            if ($b['obrazok'] !== '' && !array_key_exists($b['obrazok'], $obrazky)) {
                $chyby["{$i}.obrazok"] = 'Vyberte obrázok z knižnice.';
            }
            if ($b['subor'] !== '' && !array_key_exists($b['subor'], $subory)) {
                $chyby["{$i}.subor"] = 'Vyberte súbor z knižnice.';
            }
            if ($b['odkaz'] !== '' && !Vzhlad::jeAdresaMenu($b['odkaz'])) {
                $chyby["{$i}.odkaz"] = 'Odkaz musí začínať http:// alebo https:// alebo byť cesta na webe (napr. /klub/); nie javascript: ani iná schéma (najviac '
                    . Vzhlad::MAX_URL . ' znakov).';
            }
            if ($b['odkaz'] === '' && $b['odkaz_text'] !== '') {
                $chyby["{$i}.odkaz"] = 'Doplňte adresu odkazu (alebo zmažte jeho text).';
            }
            if ($b['obrazok'] !== '' && $b['alt'] === '') {
                $b['alt'] = mb_substr($obrazky[$b['obrazok']] ?? '', 0, self::MAX['alt']);
            }
            if ($b['subor'] !== '' && $b['subor_text'] === '') {
                $b['subor_text'] = mb_substr($subory[$b['subor']] ?? '', 0, self::MAX['subor_text']);
            }
            if ($b['obrazok'] === '') {
                $b['alt'] = '';
            }
            if ($b['subor'] === '') {
                $b['subor_text'] = '';
            }
            // prázdny blok (bez nadpisu, textu, obrázka, odkazu aj súboru) sa neuloží
            if ($b['nadpis'] !== '' || $b['text'] !== '' || $b['obrazok'] !== '' || $b['odkaz'] !== '' || $b['subor'] !== '') {
                $bloky[] = $b;
            }
        }
        if (count($bloky) > self::MAX_BLOKOV) {
            $chyby['bloky'] = 'Stránka môže mať najviac ' . self::MAX_BLOKOV . ' blokov.';
        }
        return [$chyby === [] ? ['nazov' => $nazov, 'uvod' => $uvod, 'bloky' => $bloky] : null, $chyby];
    }

    /**
     * Text bloku ako HTML v povolených značkách. Text bez blokových značiek (napísaný bez tlačidla Odsek) sa rozdelí na odseky
     * podľa prázdnych riadkov a riadky oddelí <br>; tučné, kurzíva a odkaz v ňom ostanú.
     */
    public static function text(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return '';
        }
        if (preg_match('~<(p|ul|ol|li|div|br|h[1-6])\b~i', $text) !== 1) {
            $odseky = preg_split('/\n\s*\n/', $text) ?: [];
            $text = implode('', array_map(static fn (string $o): string => '<p>' . str_replace("\n", '<br>', trim($o)) . '</p>', $odseky));
        }
        return trim(CistenieHtml::cisti($text, CistenieHtml::ZNACKY_BLOKU));
    }

    /** Chyba adresy (slug) vlastnej stránky alebo null. $obsadene = adresy, ktoré už na webe sú (stránky, preteky). @param list<string> $obsadene */
    public static function chybaAdresy(string $slug, array $rezervovane, array $obsadene): ?string
    {
        if (!NovyPretek::jeSlug($slug)) {
            return 'Adresa smie mať 2 až 40 znakov: malé písmená bez diakritiky, číslice a pomlčky medzi nimi.';
        }
        if (in_array($slug, $rezervovane, true)) {
            return 'Adresa „' . $slug . '“ je vyhradená pre inú časť webu. Zvoľte inú.';
        }
        if (in_array($slug, $obsadene, true)) {
            return 'Adresu „' . $slug . '“ už na tomto webe má iná stránka alebo pretek. Zvoľte inú.';
        }
        return null;
    }

    /** @param array<string, mixed> $b @return array<string, string> */
    private static function blok(array $b): array
    {
        $von = [];
        foreach (VlastnaStranka::POLIA_BLOKU as $k) {
            $von[$k] = is_string($b[$k] ?? null) ? $b[$k] : '';
        }
        return $von;
    }
}

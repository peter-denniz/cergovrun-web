<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use InvalidArgumentException;
use JsonException;

/**
 * Zapisuje JSON v tvare súborov data/*.json (bajtovo rovnako): 1 medzera odsadenia, UTF-8 bez escapovania,
 * koncový riadok. Tvar je ručne zalomený, preto platí pravidlo, ktoré dáta spĺňajú:
 *  - koreň je vždy rozbalený, v rozložení 'entity' sú rozbalené aj položky koreňového poľa (novinky, preteky);
 *  - pole objektov je rozbalené (po jednom objekte na riadok), objekt s rozbalenou položkou je rozbalený,
 *    rovnako objekt, ktorého všetky hodnoty sú objekty (rekordy);
 *  - všetko ostatné je v jednom riadku s ", " a ": " ({"a": 1, "b": [1, 2]}).
 * Rozloženie 'trate': koreň rozbalený, hodnoty (body trás) v jednom riadku bez medzier.
 */
final class Formatovac
{
    public const ENTITY = 'entity';
    public const RIADKY = 'riadky';
    public const OBJEKT = 'objekt';
    public const TRATE = 'trate';

    private const VLAJKY = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS
        | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** Celý súbor vrátane koncového riadku. */
    public static function subor(array $hodnota, string $rozlozenie): string
    {
        self::nastav();
        if ($rozlozenie === self::TRATE) {
            return self::trate($hodnota) . "\n";
        }
        if (!in_array($rozlozenie, [self::ENTITY, self::RIADKY, self::OBJEKT], true)) {
            throw new InvalidArgumentException("Neznáme rozloženie '{$rozlozenie}'");
        }
        return self::uzol($hodnota, 0, $rozlozenie === self::ENTITY) . "\n";
    }

    /** Kompaktný JSON na uloženie do DB (poradie kľúčov sa zachová). */
    public static function kompaktne(mixed $hodnota): string
    {
        self::nastav();
        return json_encode($hodnota, self::VLAJKY);
    }

    /** @throws JsonException */
    public static function nacitaj(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    private static function nastav(): void
    {
        ini_set('serialize_precision', '-1'); // najkratší zápis čísla, ktorý sa vráti rovnaký (49.20393, nie 49.203929999)
    }

    private static function trate(array $trate): string
    {
        $riadky = [];
        foreach ($trate as $kluc => $hodnota) {
            $riadky[] = ' ' . self::skalar((string) $kluc) . ': ' . self::skalar($hodnota);
        }
        return "{\n" . implode(",\n", $riadky) . "\n}";
    }

    private static function jeObjekt(mixed $v): bool
    {
        return is_array($v) && $v !== [] && !array_is_list($v);
    }

    private static function rozbalit(array $v, int $hlbka, bool $entity): bool
    {
        if ($v === []) {
            return false;
        }
        if ($hlbka === 0 || ($entity && $hlbka === 1)) {
            return true;
        }
        if (array_is_list($v)) {
            return count(array_filter($v, [self::class, 'jeObjekt'])) === count($v);
        }
        if (count(array_filter($v, [self::class, 'jeObjekt'])) === count($v)) {
            return true;
        }
        foreach ($v as $dieta) {
            if (is_array($dieta) && self::rozbalit($dieta, $hlbka + 1, $entity)) {
                return true;
            }
        }
        return false;
    }

    private static function uzol(mixed $v, int $hlbka, bool $entity): string
    {
        if (!is_array($v)) {
            return self::skalar($v);
        }
        if (!self::rozbalit($v, $hlbka, $entity)) {
            return self::riadok($v);
        }
        $zoznam = array_is_list($v);
        $odsadenie = str_repeat(' ', $hlbka + 1);
        $casti = [];
        foreach ($v as $kluc => $dieta) {
            $nazov = $zoznam ? '' : self::skalar((string) $kluc) . ': ';
            $casti[] = $odsadenie . $nazov . self::uzol($dieta, $hlbka + 1, $entity);
        }
        return ($zoznam ? '[' : '{') . "\n" . implode(",\n", $casti) . "\n" . str_repeat(' ', $hlbka) . ($zoznam ? ']' : '}');
    }

    private static function riadok(mixed $v): string
    {
        if (!is_array($v)) {
            return self::skalar($v);
        }
        if ($v === []) {
            return '[]';
        }
        if (array_is_list($v)) {
            return '[' . implode(', ', array_map(self::riadok(...), $v)) . ']';
        }
        $casti = [];
        foreach ($v as $kluc => $dieta) {
            $casti[] = self::skalar((string) $kluc) . ': ' . self::riadok($dieta);
        }
        return '{' . implode(', ', $casti) . '}';
    }

    private static function skalar(mixed $v): string
    {
        return json_encode($v, self::VLAJKY);
    }
}

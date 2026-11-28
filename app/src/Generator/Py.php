<?php
declare(strict_types=1);

namespace Cergovrun\Generator;

use RuntimeException;

/**
 * Pomocné funkcie, ktoré sa správajú presne ako ich náprotivky v Pythone (nastroje/zostav.py).
 * Generátor musí dávať bajtovo rovnaký výstup ako zostav.py, preto nepoužíva trim(), htmlspecialchars()
 * ani json_encode() priamo: každá z nich sa v okrajových prípadoch líši.
 */
final class Py
{
    /** Znaky, ktoré Python str.strip() bez argumentu odstráni (str.isspace()). */
    private const BIELE = '\x{09}-\x{0D}\x{1C}-\x{20}\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    /** Python str.strip(): okraje bez bielych znakov podľa Pythonu (na rozdiel od trim() aj \f a NBSP, nie \0). */
    public static function strip(string $text): string
    {
        return self::regex('/^[' . self::BIELE . ']+|[' . self::BIELE . ']+\z/u', '', $text);
    }

    /** Python html.escape(text, quote=True): & < > " ' -> &amp; &lt; &gt; &quot; &#x27;. */
    public static function escape(string $text): string
    {
        return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#x27;']);
    }

    /**
     * Python Path.read_text(encoding="utf-8"): text s univerzálnymi koncami riadkov (\r\n aj \r -> \n),
     * BOM ostáva. Neplatné UTF-8 = chyba (Python by tiež skončil chybou).
     */
    public static function citajText(string $cesta): string
    {
        $text = @file_get_contents($cesta);
        if ($text === false) {
            throw new RuntimeException("Súbor sa nedá prečítať: {$cesta}");
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeException("Súbor nie je v UTF-8: {$cesta}");
        }
        return strtr($text, ["\r\n" => "\n", "\r" => "\n"]);
    }

    /** json.loads(read_text(...)) ako asociatívne pole (poradie kľúčov sa zachová). */
    public static function citajJson(string $cesta): mixed
    {
        return json_decode(self::citajText($cesta), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Python json.dumps(hodnota, ensure_ascii=False): oddeľovače ", " a ": ", / a Unicode bez escapovania.
     * Limity: prázdne pole je vždy [] (PHP nerozlíši {} od []); desatinné čísla nemusia byť zapísané ako v Pythone
     * (weby.json obsahuje len reťazce).
     */
    public static function jsonDumps(mixed $hodnota): string
    {
        if (is_array($hodnota)) {
            if (array_is_list($hodnota)) {
                return '[' . implode(', ', array_map(self::jsonDumps(...), $hodnota)) . ']';
            }
            $casti = [];
            foreach ($hodnota as $kluc => $v) {
                $casti[] = self::jsonDumps((string) $kluc) . ': ' . self::jsonDumps($v);
            }
            return '{' . implode(', ', $casti) . '}';
        }
        if (is_float($hodnota)) {
            return json_encode($hodnota, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        }
        return json_encode(
            $hodnota,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR
        );
    }

    /**
     * urllib.parse.urlsplit pre časti, ktoré generátor potrebuje: ['netloc' => ..., 'path' => ...].
     * netloc obsahuje aj port (na rozdiel od parse_url()).
     */
    public static function urlsplit(string $adresa): array
    {
        preg_match('~^(?:([A-Za-z][A-Za-z0-9+.\-]*):)?(?://([^/?#]*))?([^?#]*)~', $adresa, $m);
        return ['netloc' => $m[2] ?? '', 'path' => $m[3] ?? ''];
    }

    /** Pravdivosť hodnoty ako v Pythone (bool(x)): "0" je pravda, prázdny reťazec, 0, [] a null nie. */
    public static function pravda(mixed $hodnota): bool
    {
        return !($hodnota === null || $hodnota === false || $hodnota === '' || $hodnota === 0
            || $hodnota === 0.0 || $hodnota === []);
    }

    /** preg_replace, ktorý pri chybe (neplatné UTF-8, limit backtrackingu) vyhodí výnimku namiesto null. */
    public static function regex(string $vzor, string $nahrada, string $text): string
    {
        $vysledok = preg_replace($vzor, $nahrada, $text);
        if ($vysledok === null) {
            throw new RuntimeException('Chyba regulárneho výrazu: ' . preg_last_error_msg());
        }
        return $vysledok;
    }
}

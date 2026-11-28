<?php
declare(strict_types=1);

namespace Cergovrun\Generator;

use RuntimeException;

/** Značky {{...}} v šablónach a adresy webov (prepis dopln a absolutna zo zostav.py). */
final class Sablona
{
    /**
     * Nahradí {{meno}} hodnotou z $hodnoty a {{odkaz web cesta}} adresou z $weby. Neznáma značka = chyba.
     * @param array<string,string> $hodnoty
     * @param array<string,array<string,mixed>> $weby
     */
    public static function dopln(string $text, array $hodnoty, array $weby): string
    {
        $vysledok = preg_replace_callback('/\{\{([^{}]*)\}\}/', function ($m) use ($hodnoty, $weby): string {
            $casti = explode(' ', Py::strip($m[1]), 3);
            if ($casti[0] === 'odkaz') {
                $web = $casti[1] ?? '';
                if (!array_key_exists($web, $weby)) {
                    throw new RuntimeException('neznámy web v odkaze: ' . $m[0]);
                }
                return Py::escape($weby[$web]['adresa'] . ($casti[2] ?? ''));
            }
            if (count($casti) === 1 && array_key_exists($casti[0], $hodnoty)) {
                return $hodnoty[$casti[0]];
            }
            if ($casti[0] === 't' && array_key_exists(Py::strip($m[1]), $hodnoty)) {
                return $hodnoty[Py::strip($m[1])]; // {{t pole}}: text stránky z polia.json (prepis alebo predvolený)
            }
            throw new RuntimeException('neznáma značka: ' . $m[0]);
        }, $text);
        if ($vysledok === null) {
            throw new RuntimeException('Chyba regulárneho výrazu: ' . preg_last_error_msg());
        }
        return $vysledok;
    }

    /**
     * 'klub galeria/x.jpg' -> úplná adresa súboru na webe klub (og:image musí byť absolútny).
     * @param array<string,array<string,mixed>> $weby
     */
    public static function absolutna(array $weby, string $cesta): string
    {
        $casti = explode(' ', $cesta, 2);
        $web = $casti[0];
        $subor = $casti[1] ?? '';
        if (!array_key_exists($web, $weby)) {
            throw new RuntimeException('neznámy web v adrese obrázka: ' . $cesta);
        }
        return $weby[$web]['adresa'] . $subor;
    }
}

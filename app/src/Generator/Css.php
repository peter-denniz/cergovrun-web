<?php

namespace Cergovrun\Generator;

use RuntimeException;

final class Css
{
    public static function blok(string $css, int $i): int
    {
        $depth = 0;
        while ($i < strlen($css)) {
            if ($css[$i] === '{') {
                $depth++;
            } elseif ($css[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i + 1;
                }
            }
            $i++;
        }
        throw new RuntimeException('neuzavretý blok v CSS');
    }

    public static function predpona(string $css, string $rozsah): string
    {
        $css = Py::regex('~/\*.*?\*/~s', '', $css);
        $von = [];
        $i = 0;
        while (true) {
            $z = strpos($css, '{', $i);
            if ($z === false) {
                $zvysok = Py::strip(substr($css, $i));
                if ($zvysok !== '') {
                    $von[] = $zvysok;
                }
                break;
            }
            $hlava = Py::strip(substr($css, $i, $z - $i));
            $koniec = self::blok($css, $z);
            $telo = substr($css, $z + 1, $koniec - $z - 2);
            if (str_starts_with($hlava, '@media') || str_starts_with($hlava, '@supports')) {
                $vnutro = self::predpona($telo, $rozsah);
                if ($vnutro !== '') {
                    $von[] = $hlava . "{\n" . $vnutro . "\n}";
                }
            } elseif (str_starts_with($hlava, '@')) {
                $von[] = $hlava . '{' . $telo . '}';
            } else {
                $nove = [];
                foreach (explode(',', $hlava) as $s) {
                    $s = Py::strip($s);
                    if ($s !== '' && preg_match('/^(:root|html|body)\b/u', $s) !== 1) {
                        $nove[] = '#' . $rozsah . ' ' . $s;
                    }
                }
                if ($nove !== []) {
                    $von[] = implode(',', $nove) . '{' . Py::strip($telo) . '}';
                }
            }
            $i = $koniec;
        }
        return implode("\n", $von);
    }
}

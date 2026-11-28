<?php
declare(strict_types=1);

namespace Cergovrun\Media;

/** Výpočet rozmerov variantov fotky (čisté funkcie bez I/O). */
final class Rozmery
{
    /**
     * Vrati rozmer po orientacii.
     *
     * @param int $sirka Sirka obrazka.
     * @param int $vyska Vyska obrazka.
     * @param int $orientacia Orientacia obrazka (1-8).
     * @return array Novy rozmer.
     */
    public static function poOrientacii(int $sirka, int $vyska, int $orientacia): array
    {
        if ($orientacia === 5 || $orientacia === 6 || $orientacia === 7 || $orientacia === 8) {
            return [$vyska, $sirka];
        }
        return [$sirka, $vyska];
    }

    /**
     * Generuje varianty rozmerov.
     *
     * @param int $sirka Sirka obrazka.
     * @param int $vyska Vyska obrazka.
     * @param array $sirky Pociatocne sirky variant.
     * @return array Varianty rozmerov.
     */
    public static function varianty(int $sirka, int $vyska, array $sirky = [480, 960, 1920]): array
    {
        if ($sirka < 1 || $vyska < 1) {
            throw new \InvalidArgumentException('Sirka a vyska musia byť väčšie ako 0.');
        }

        sort($sirky);
        $sirky = array_unique($sirky);
        $sirky = array_filter($sirky, function($s) { return $s > 0; });
        if (empty($sirky)) {
            throw new \InvalidArgumentException('Po filtrácii nie sú žiadne platné sirky.');
        }

        $max = max($sirky);
        $najvacsia = min($sirka, $max);
        $result = [];

        foreach ($sirky as $s) {
            if ($s < $najvacsia) {
                $result[] = [$s, max(1, (int) round($vyska * $s / $sirka))];
            }
        }
        $result[] = [$najvacsia, max(1, (int) round($vyska * $najvacsia / $sirka))];

        usort($result, function($a, $b) {
            return $a[0] <=> $b[0];
        });

        return $result;
    }

    /**
     * Vybere hlavní variantu.
     *
     * @param array $varianty Varianty rozmerov.
     * @param int $ciel Maximálna šírka.
     * @return array Vybraná varianta.
     */
    public static function hlavny(array $varianty, int $ciel = 960): array
    {
        if (empty($varianty)) {
            throw new \InvalidArgumentException('Neboli poskytnuté žiadne varianty.');
        }

        $hlavny = null;
        foreach ($varianty as $variant) {
            if ($variant[0] > $ciel) {
                continue;
            }
            if ($hlavny === null || $variant[0] > $hlavny[0]) {
                $hlavny = $variant;
            }
        }

        if ($hlavny === null) {
            $hlavny = $varianty[0];
        }

        return $hlavny;
    }
}

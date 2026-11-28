<?php

declare(strict_types=1);

namespace Cergovrun\Obsah;

/**
 * Trieda obsahujúca statické metódy pre zlučovanie reťazcov a objektov.
 */
final class Preklad
{
    /**
     * Zlučuje hodnoty z reťazca SK a EN s prioritou EN.
     *
     * @param mixed $sk Hodnota v reťazci SK
     * @param mixed $en Hodnota v reťazci EN
     * @return mixed Vrátí hodnotu v reťazci EN, ak je neprázdna; inak hodnotu v reťazci SK
     */
    public static function zluc(mixed $sk, mixed $en): mixed
    {
        if (is_string($sk) && is_string($en) && trim($en) !== '') {
            return $en;
        }

        if (is_scalar($sk) || is_null($en)) {
            return $sk;
        }

        if (is_array($sk)) {
            $enPole = is_array($en) ? $en : [];
            $result = [];

            if (array_is_list($sk)) {
                foreach ($sk as $i => $v) {
                    $result[] = self::zluc($v, $enPole[$i] ?? null);
                }
            } else {
                foreach ($sk as $k => $v) {
                    $result[$k] = self::zluc($v, $enPole[$k] ?? null);
                }
            }

            return $result;
        }

        return $sk;
    }

    /**
     * Zlučuje zoznamy objektov SK a EN podľa kľúča 'slug'.
     *
     * @param array $sk Zoznam objektov SK
     * @param array $en Zoznam objektov EN
     * @return array Vrátí zoznam objektov SK s nahradenými hodnotami z EN, kde je zhoda podľa 'slug'
     */
    public static function zlucPreteky(array $sk, array $en): array
    {
        $result = [];

        foreach ($sk as $prvok) {
            $zhoda = null;
            foreach ($en as $e) {
                if (is_array($e) && ($e['slug'] ?? null) === ($prvok['slug'] ?? null)) {
                    $zhoda = $e;
                    break;
                }
            }
            $result[] = $zhoda === null ? $prvok : self::zluc($prvok, $zhoda);
        }

        return $result;
    }
}

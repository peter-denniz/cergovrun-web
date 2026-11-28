<?php
declare(strict_types=1);

namespace Cergovrun\Generator;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** Práca so súbormi pre generátor: obdoby shutil.copytree, shutil.rmtree a zapis() zo zostav.py. */
final class Subory
{
    /**
     * Spojí cestu a relatívnu časť a lexikálne vyrieši `.` a `..` (ako Windows pri "stranky/../spolocne").
     * Ukázať nad $zaklad nesmie.
     */
    public static function cesta(string $zaklad, string $relativna): string
    {
        $casti = [];
        foreach (preg_split('~[\\\\/]+~', $relativna) as $cast) {
            if ($cast === '' || $cast === '.') {
                continue;
            }
            if ($cast === '..') {
                if ($casti === []) {
                    throw new RuntimeException("Cesta {$relativna} ukazuje mimo {$zaklad}");
                }
                array_pop($casti);
                continue;
            }
            $casti[] = $cast;
        }
        return $casti === [] ? $zaklad : rtrim($zaklad, '\\/') . '/' . implode('/', $casti);
    }

    /** Zapíše text bez zmeny koncov riadkov (Python write_text(newline="\n")), vytvorí priečinky. */
    public static function zapis(string $cesta, string $text): void
    {
        self::priecinok(dirname($cesta));
        if (file_put_contents($cesta, $text) !== strlen($text)) {
            throw new RuntimeException("Zápis do {$cesta} zlyhal");
        }
    }

    public static function priecinok(string $cesta): void
    {
        if (!is_dir($cesta) && !mkdir($cesta, 0775, true) && !is_dir($cesta)) {
            throw new RuntimeException("Nepodarilo sa vytvoriť priečinok {$cesta}");
        }
    }

    /**
     * shutil.copytree: skopíruje priečinok bajtovo aj s prázdnymi podpriečinkami. Názvy z $vynechat sa preskočia
     * v každej hĺbke (ignore_patterns). Bez $ajExistujuci je existujúci cieľ chyba (ako v Pythone).
     * @param list<string> $vynechat
     */
    public static function kopiruj(string $zdroj, string $ciel, array $vynechat = [], bool $ajExistujuci = false): void
    {
        if (!is_dir($zdroj)) {
            throw new RuntimeException("Priečinok {$zdroj} neexistuje");
        }
        if (file_exists($ciel) && !$ajExistujuci) {
            throw new RuntimeException("Cieľ {$ciel} už existuje");
        }
        self::priecinok($ciel);
        foreach (new FilesystemIterator($zdroj, FilesystemIterator::SKIP_DOTS) as $polozka) {
            $nazov = $polozka->getFilename();
            if (in_array($nazov, $vynechat, true)) {
                continue;
            }
            $kam = $ciel . '/' . $nazov;
            if ($polozka->isDir()) {
                self::kopiruj($polozka->getPathname(), $kam, $vynechat, $ajExistujuci);
            } elseif (!copy($polozka->getPathname(), $kam)) {
                throw new RuntimeException("Kopírovanie {$polozka->getPathname()} zlyhalo");
            }
        }
    }

    /** shutil.rmtree: zmaže priečinok aj s obsahom. */
    public static function zmaz(string $cesta): void
    {
        if (!is_dir($cesta)) {
            return;
        }
        $polozky = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cesta, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($polozky as $p) {
            $ok = $p->isDir() && !$p->isLink() ? rmdir($p->getPathname()) : unlink($p->getPathname());
            if (!$ok) {
                throw new RuntimeException("Mazanie {$p->getPathname()} zlyhalo");
            }
        }
        if (!rmdir($cesta)) {
            throw new RuntimeException("Mazanie {$cesta} zlyhalo");
        }
    }

    public static function jePrazdny(string $cesta): bool
    {
        return !(new FilesystemIterator($cesta, FilesystemIterator::SKIP_DOTS))->valid();
    }
}

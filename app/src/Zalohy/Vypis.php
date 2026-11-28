<?php
declare(strict_types=1);

namespace Cergovrun\Zalohy;

use Closure;
use PDO;
use RuntimeException;

/**
 * Výpis DB do SQL a jeho nahratie (krok 9) v čistom PHP cez PDO – bez mysqldump (na hostingu nemusí byť exec).
 *
 * Tabuľky adm_* a vyz_* (aj adm_migracie). Každý príkaz je na **jednom riadku** a končí `;`:
 * DROP TABLE IF EXISTS, CREATE TABLE zo SHOW CREATE TABLE (riadky spojené, reťazce v ňom MySQL escapuje) a jeden INSERT
 * na riadok tabuľky. Hodnoty: celé čísla ako číslo, NULL ako NULL, binárne stĺpce X'…', ostatné _utf8mb4 X'…'.
 * Hex zápis nezávisí od sql_mode (NO_BACKSLASH_ESCAPES), zachová `;` na konci riadku v HTML, nové riadky, emoji
 * aj rozdiel NULL / ''. Súbor sa dá nahrať aj cez phpMyAdmin alebo klienta mysql.
 * Dáta sa čítajú v jednej transakcii s konzistentným snímkom (InnoDB), takže záloha je súdržná aj počas úprav.
 */
final class Vypis
{
    private const CELE = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];
    private const BINARNE = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'];

    /**
     * Zapíše výpis po častiach cez $zapis. Vráti [tabuľka => počet riadkov].
     * @param Closure(string): void $zapis
     * @return array<string, int>
     */
    public static function zapis(PDO $db, Closure $zapis, string $cas): array
    {
        $tabulky = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_TYPE = 'BASE TABLE' AND (TABLE_NAME LIKE 'adm\\_%' OR TABLE_NAME LIKE 'vyz\\_%') ORDER BY TABLE_NAME")
            ->fetchAll(PDO::FETCH_COLUMN);
        if ($tabulky === []) {
            throw new RuntimeException('V databáze nie sú tabuľky adm_* ani vyz_*');
        }
        $struktura = [];
        foreach ($tabulky as $t) {
            $struktura[$t] = self::struktura((string) $db->query('SHOW CREATE TABLE ' . self::meno($t))->fetch(PDO::FETCH_NUM)[1]);
        }
        $zapis("-- Záloha databázy Čergovrun (administrácia a Výzvy), {$cas} UTC. Nahratie: app/obnov-zalohu.php alebo phpMyAdmin.\n"
            . "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;\nSET FOREIGN_KEY_CHECKS = 0;\n");
        $pocty = [];
        $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            foreach ($tabulky as $t) {
                $stlpce = self::stlpce($db, $t);
                $zapis("\nDROP TABLE IF EXISTS " . self::meno($t) . ";\n" . $struktura[$t] . ";\n");
                $zoznam = implode(', ', array_map(self::meno(...), array_keys($stlpce)));
                $q = $db->query('SELECT ' . $zoznam . ' FROM ' . self::meno($t) . self::poradie($db, $t));
                $n = 0;
                while (($r = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $hodnoty = [];
                    foreach ($stlpce as $s => $druh) {
                        $hodnoty[] = self::hodnota($r[$s], $druh);
                    }
                    $zapis('INSERT INTO ' . self::meno($t) . ' (' . $zoznam . ') VALUES (' . implode(', ', $hodnoty) . ");\n");
                    $n++;
                }
                $pocty[$t] = $n;
            }
        } finally {
            $db->exec('COMMIT');
        }
        $zapis("\nSET FOREIGN_KEY_CHECKS = 1;\n");
        return $pocty;
    }

    /** Nahrá výpis zo zapis() (príkaz na riadok; prázdne riadky a komentáre `--` preskočí). Vráti počet príkazov. */
    public static function nahraj(PDO $db, string $sql): int
    {
        $n = 0;
        foreach (preg_split('/\r?\n/', $sql) ?: [] as $riadok) {
            if ($riadok === '' || str_starts_with($riadok, '--')) {
                continue;
            }
            if (!str_ends_with($riadok, ';')) {
                throw new RuntimeException('Výpis je poškodený alebo neúplný (príkaz bez ; na konci riadku)');
            }
            $db->exec($riadok);
            $n++;
        }
        return $n;
    }

    /**
     * CREATE TABLE na jeden riadok. Kolácia stĺpca rovnaká ako kolácia tabuľky sa vynechá (stĺpec ju zdedí): MySQL 8 by inak
     * po nahratí ukazoval pri stĺpcoch navyše CHARACTER SET a štruktúra by sa líšila od tej z migrácií (význam je rovnaký).
     */
    private static function struktura(string $create): string
    {
        $create = str_replace(["\r\n", "\n"], ' ', $create);
        $koniec = strrpos($create, ') ENGINE=');
        if ($koniec === false || !preg_match('/ DEFAULT CHARSET=(\w+) COLLATE=(\w+)/', substr($create, $koniec), $m)) {
            return $create;
        }
        $stlpce = (string) preg_replace('/ (?:CHARACTER SET ' . $m[1] . ' )?COLLATE ' . $m[2] . '(?=[ ,])/', '', substr($create, 0, $koniec));
        return $stlpce . substr($create, $koniec);
    }

    /** @return array<string, string> [stĺpec => 'cele'|'bin'|'text'] v poradí tabuľky */
    private static function stlpce(PDO $db, string $tabulka): array
    {
        $q = $db->prepare('SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
            ORDER BY ORDINAL_POSITION');
        $q->execute([$tabulka]);
        $von = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$s, $typ]) {
            $typ = strtolower((string) $typ);
            $von[(string) $s] = in_array($typ, self::CELE, true) ? 'cele' : (in_array($typ, self::BINARNE, true) ? 'bin' : 'text');
        }
        return $von;
    }

    /** Poradie podľa primárneho kľúča (výpis je potom pri rovnakých dátach rovnaký). */
    private static function poradie(PDO $db, string $tabulka): string
    {
        $q = $db->prepare("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
            AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION");
        $q->execute([$tabulka]);
        $pk = $q->fetchAll(PDO::FETCH_COLUMN);
        return $pk === [] ? '' : ' ORDER BY ' . implode(', ', array_map(self::meno(...), $pk));
    }

    private static function hodnota(mixed $v, string $druh): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if ($druh === 'cele' && (is_int($v) || preg_match('/^-?\d{1,20}$/D', (string) $v))) {
            return (string) $v;
        }
        $hex = "X'" . bin2hex((string) $v) . "'";
        return $druh === 'bin' ? $hex : '_utf8mb4 ' . $hex;
    }

    private static function meno(string $s): string
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $s)) {
            throw new RuntimeException('Nečakaný názov v DB: ' . $s);
        }
        return '`' . $s . '`';
    }
}

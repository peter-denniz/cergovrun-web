<?php
declare(strict_types=1);

namespace Cergovrun;

use InvalidArgumentException;
use PDO;

/**
 * PDO pripojenie k MariaDB 11.4 / MySQL 8.4.
 * utf8mb4, výnimky pri chybe, skutočné prepared statements (bez emulácie), prísny sql_mode, čas v UTC.
 */
final class Db
{
    public const SQL_MODE = 'STRICT_ALL_TABLES,ONLY_FULL_GROUP_BY,NO_ZERO_IN_DATE,NO_ZERO_DATE,'
        . 'ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    /**
     * @param array{host?:string, port?:int, nazov?:string, pouzivatel?:string, heslo?:string} $db
     * @param bool $bezDatabazy pripojí sa bez zvolenej DB (napr. na vytvorenie testovacej DB)
     */
    public static function pripoj(array $db, bool $bezDatabazy = false): PDO
    {
        $host = (string) ($db['host'] ?? '127.0.0.1');
        $port = (int) ($db['port'] ?? 3306);
        $nazov = (string) ($db['nazov'] ?? '');
        if (!$bezDatabazy && $nazov === '') {
            throw new InvalidArgumentException('V konfigurácii chýba db.nazov');
        }
        $dsn = "mysql:host={$host};port={$port};charset=utf8mb4";
        if (!$bezDatabazy) {
            $dsn .= ";dbname={$nazov}";
        }
        $pdo = new PDO($dsn, (string) ($db['pouzivatel'] ?? ''), (string) ($db['heslo'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("SET SESSION sql_mode = '" . self::SQL_MODE . "'");
        $pdo->exec("SET SESSION time_zone = '+00:00'");
        return $pdo;
    }
}

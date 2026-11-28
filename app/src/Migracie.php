<?php
declare(strict_types=1);

namespace Cergovrun;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Spúšťač migrácií SQL z app/migracie/ (súbory NNNN_nazov.sql, v poradí podľa názvu).
 *
 * - Spustené migrácie sa evidujú v tabuľke adm_migracie (názov, kontrolný súčet SHA-256, čas).
 * - DDL v MariaDB/MySQL sa potvrdzuje samo (bez rollbacku), preto sa príkazy spúšťajú po jednom
 *   a migrácia sa zapíše až keď prebehnú všetky. Pri chybe sa vyhodí výnimka s názvom súboru a príkazu.
 * - Zmenená už spustená migrácia = chyba (nová zmena patrí do novej migrácie).
 * - Pravidlo pre súbory: príkaz končí ";" na konci riadku, bodkočiarka nesmie byť na konci riadku
 *   vnútri reťazca; komentáre len celé riadky "-- ...". Žiadne procedúry ani DELIMITER.
 */
final class Migracie
{
    private const ZAMOK = 'cergovrun_migracie';

    public function __construct(private readonly PDO $db, private readonly string $priecinok)
    {
    }

    public static function predvolenyPriecinok(): string
    {
        return dirname(__DIR__) . '/migracie';
    }

    /**
     * Spustí všetky nespustené migrácie.
     * @return list<string> názvy práve spustených migrácií
     */
    public function spusti(): array
    {
        $zamok = $this->db->query("SELECT GET_LOCK('" . self::ZAMOK . "', 30)")->fetchColumn();
        if ((int) $zamok !== 1) {
            throw new RuntimeException('Migrácie práve spúšťa iný proces');
        }
        try {
            $this->vytvorEvidenciu();
            $spustene = $this->spustene();
            $nove = [];
            foreach ($this->subory() as $nazov => $cesta) {
                $sql = (string) file_get_contents($cesta);
                $sucet = self::kontrolnySucet($sql);
                if (isset($spustene[$nazov])) {
                    if (!hash_equals($spustene[$nazov], $sucet)) {
                        throw new RuntimeException("Migrácia {$nazov} sa po spustení zmenila; zmenu daj do novej migrácie");
                    }
                    continue;
                }
                foreach (self::rozdel($sql) as $i => $prikaz) {
                    try {
                        $this->db->exec($prikaz);
                    } catch (Throwable $e) {
                        throw new RuntimeException(
                            "Migrácia {$nazov}, príkaz " . ($i + 1) . ' zlyhal: ' . $e->getMessage(),
                            0,
                            $e
                        );
                    }
                }
                $zapis = $this->db->prepare('INSERT INTO adm_migracie (nazov, kontrolny_sucet) VALUES (?, ?)');
                $zapis->execute([$nazov, $sucet]);
                $nove[] = $nazov;
            }
            return $nove;
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('" . self::ZAMOK . "')");
        }
    }

    /**
     * Lacná kontrola bez zápisu (administrácia ju volá raz na požiadavku): súbory, ktoré v adm_migracie chýbajú,
     * a už spustené, ktorých súbor sa zmenil. Chýbajúca tabuľka adm_migracie = chýbajú všetky.
     * @return array{chybajuce: list<string>, zmenene: list<string>}
     */
    public function stav(): array
    {
        try {
            $spustene = $this->spustene();
        } catch (\PDOException) {
            $spustene = [];
        }
        $chybajuce = [];
        $zmenene = [];
        foreach ($this->subory() as $nazov => $cesta) {
            if (!isset($spustene[$nazov])) {
                $chybajuce[] = $nazov;
            } elseif (!hash_equals($spustene[$nazov], self::kontrolnySucet((string) file_get_contents($cesta)))) {
                $zmenene[] = $nazov;
            }
        }
        return ['chybajuce' => $chybajuce, 'zmenene' => $zmenene];
    }

    /** @return array<string, string> názov => cesta, zoradené */
    public function subory(): array
    {
        $subory = [];
        foreach (glob($this->priecinok . '/*.sql') ?: [] as $cesta) {
            $nazov = basename($cesta);
            if (!preg_match('/^\d{4}_[a-z0-9_]+\.sql$/', $nazov)) {
                throw new RuntimeException("Neplatný názov migrácie: {$nazov} (čakám NNNN_nazov.sql)");
            }
            $subory[$nazov] = $cesta;
        }
        ksort($subory, SORT_STRING);
        return $subory;
    }

    /** SHA-256 bez BOM a s koncami riadkov \n, aby CRLF z Windows a LF na serveri dali rovnaký súčet. */
    public static function kontrolnySucet(string $sql): string
    {
        $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
        return hash('sha256', str_replace(["\r\n", "\r"], "\n", $sql));
    }

    /** @return list<string> jednotlivé príkazy bez komentárov */
    public static function rozdel(string $sql): array
    {
        $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
        $riadky = [];
        foreach (preg_split('/\R/', $sql) ?: [] as $riadok) {
            if (preg_match('/^\s*--/', $riadok)) {
                continue;
            }
            $riadky[] = $riadok;
        }
        $prikazy = [];
        foreach (preg_split('/;[ \t]*(?:\R|$)/', implode("\n", $riadky)) ?: [] as $prikaz) {
            $prikaz = trim($prikaz);
            if ($prikaz !== '') {
                $prikazy[] = $prikaz;
            }
        }
        return $prikazy;
    }

    private function vytvorEvidenciu(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS adm_migracie (
                nazov VARCHAR(190) NOT NULL PRIMARY KEY,
                kontrolny_sucet CHAR(64) NOT NULL,
                spustene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /** @return array<string, string> názov => kontrolný súčet */
    private function spustene(): array
    {
        $vysledok = [];
        foreach ($this->db->query('SELECT nazov, kontrolny_sucet FROM adm_migracie') as $r) {
            $vysledok[$r['nazov']] = $r['kontrolny_sucet'];
        }
        return $vysledok;
    }
}

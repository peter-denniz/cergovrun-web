<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Db;
use Cergovrun\Migracie;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Základ testov administrácie: testovacia DB (názov musí končiť _test) sa raz za triedu zmaže, vytvorí
 * a zmigruje; pred každým testom sa vyprázdnia tabuľky adm_*. Hodiny sú posúvateľné ($this->posun()).
 */
abstract class DbTestCase extends TestCase
{
    private static ?PDO $spojenie = null;
    protected PDO $db;
    protected DateTimeImmutable $cas;

    public static function setUpBeforeClass(): void
    {
        $nazov = (string) getenv('CERGOVRUN_TEST_DB_NAZOV');
        if (!preg_match('/^[a-z0-9_]+_test$/', $nazov)) {
            self::fail("Testovacia DB musí končiť na _test (je '{$nazov}'), test ju maže");
        }
        $konfig = [
            'host' => (string) getenv('CERGOVRUN_TEST_DB_HOST'),
            'port' => (int) getenv('CERGOVRUN_TEST_DB_PORT'),
            'nazov' => $nazov,
            'pouzivatel' => (string) getenv('CERGOVRUN_TEST_DB_POUZIVATEL'),
            'heslo' => (string) getenv('CERGOVRUN_TEST_DB_HESLO'),
        ];
        $server = Db::pripoj($konfig, bezDatabazy: true);
        $server->exec("DROP DATABASE IF EXISTS `{$nazov}`");
        $server->exec("CREATE DATABASE `{$nazov}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        self::$spojenie = Db::pripoj($konfig);
        (new Migracie(self::$spojenie, Migracie::predvolenyPriecinok()))->spusti();
    }

    public static function tearDownAfterClass(): void
    {
        self::$spojenie = null;
    }

    protected function setUp(): void
    {
        $this->db = self::$spojenie;
        $this->db->exec('DELETE FROM adm_historia');
        // Výzvy (krok 8): rebríček prázdny, výzva späť na východiskový riadok z migrácie 0002
        $this->db->exec('DELETE FROM vyz_zaznamy');
        $this->db->exec('DELETE FROM vyz_vyzva');
        $this->db->exec("INSERT INTO vyz_vyzva (id, nazov, text, aktivna) VALUES (1, '', '', 0)");
        $this->db->exec('DELETE FROM adm_media');
        $this->db->exec('DELETE FROM adm_obsah');
        $this->db->exec('DELETE FROM adm_stranky');
        $this->db->exec('DELETE FROM adm_nastavenia');
        $this->db->exec('DELETE FROM adm_tokeny');
        $this->db->exec('DELETE FROM adm_prihlasenia');
        $this->db->exec('DELETE FROM adm_pouzivatelia');
        $this->cas = new DateTimeImmutable('2026-11-28 10:00:00', new DateTimeZone('UTC'));
    }

    /** @return Closure(): DateTimeImmutable */
    protected function hodiny(): Closure
    {
        return fn (): DateTimeImmutable => $this->cas;
    }

    protected function posun(int $sekundy): void
    {
        $this->cas = $this->cas->modify(($sekundy >= 0 ? '+' : '') . $sekundy . ' seconds');
    }
}

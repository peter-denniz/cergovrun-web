<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\Roly;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RolyHeslaTest extends TestCase
{
    /** @return iterable<array{string, string, bool}> */
    public static function opravnenia(): iterable
    {
        $tabulka = [
            //                 redaktor admin  hlavny
            'prehlad' => [true, true, true],
            'novinky' => [true, true, true],
            'fotky' => [true, true, true],
            'subory' => [true, true, true],
            'texty_stranok' => [true, true, true],
            'nova_stranka' => [false, true, true],
            'bloky' => [false, true, true],
            'preteky' => [false, true, true],
            'preteky_zmazat' => [false, false, true],
            'stranky_zmazat' => [false, false, true],
            'vyzvy_rebricek' => [false, true, true],
            'vzhlad' => [false, true, true],
            'historia' => [false, true, true],
            'zalohy' => [false, true, true],
            'zalohy_stiahnut' => [false, false, true],
            'pouzivatelia' => [false, false, true],
            'migracie' => [false, false, true],
        ];
        foreach ($tabulka as $opravnenie => [$r, $a, $h]) {
            yield "redaktor/$opravnenie" => ['redaktor', $opravnenie, $r];
            yield "admin/$opravnenie" => ['admin', $opravnenie, $a];
            yield "hlavny_admin/$opravnenie" => ['hlavny_admin', $opravnenie, $h];
        }
    }

    #[DataProvider('opravnenia')]
    public function testOpravneniaPodlaZadania(string $rola, string $opravnenie, bool $smie): void
    {
        self::assertSame($smie, Roly::smie($rola, $opravnenie));
    }

    public function testTabulkaPokryvaVsetkyOpravnenia(): void
    {
        self::assertCount(count(Roly::OPRAVNENIA) * 3, iterator_to_array(self::opravnenia()));
    }

    public function testNeznameOpravnenieAleboRolaJeZakazana(): void
    {
        self::assertFalse(Roly::smie('hlavny_admin', 'neexistuje'));
        self::assertFalse(Roly::smie('superadmin', 'prehlad'));
        self::assertFalse(Roly::smie(null, 'prehlad'));
    }

    public function testHashJeArgon2idAOveriSa(): void
    {
        $hash = Hesla::hash('správne heslo 123');
        self::assertStringStartsWith('$argon2id$', $hash);
        self::assertTrue(Hesla::over('správne heslo 123', $hash));
        self::assertFalse(Hesla::over('zlé heslo 12345', $hash));
        self::assertFalse(Hesla::over('cokolvek', null));
        self::assertFalse(Hesla::potrebujeNovy($hash));
        self::assertTrue(Hesla::potrebujeNovy(password_hash('x', PASSWORD_BCRYPT)));
    }

    public function testPravidlaNovehoHesla(): void
    {
        self::assertNull(Hesla::chyba('dlhe-heslo-1', 'dlhe-heslo-1'));
        self::assertSame('Heslá sa nezhodujú.', Hesla::chyba('dlhe-heslo-1', 'dlhe-heslo-2'));
        self::assertStringContainsString('aspoň 10', (string) Hesla::chyba('kratke', 'kratke'));
        self::assertNotNull(Hesla::chyba(str_repeat('a', 201), str_repeat('a', 201)));
        $g = Hesla::vygeneruj();
        self::assertSame(20, strlen($g));
        self::assertNull(Hesla::chyba($g, $g));
    }
}

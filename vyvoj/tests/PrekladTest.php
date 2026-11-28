<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Obsah\Preklad;
use PHPUnit\Framework\TestCase;

/** Výber EN hodnoty so záložnou SK (krok 7). Čistá funkcia bez DB. */
final class PrekladTest extends TestCase
{
    public function testPrazdneEnPoleUkazeSk(): void
    {
        self::assertSame('Štart', Preklad::zluc('Štart', ''));
        self::assertSame('Štart', Preklad::zluc('Štart', '   '));
        self::assertSame('Štart', Preklad::zluc('Štart', null));
        self::assertSame('Štart', Preklad::zluc('Štart', ['x']));
        self::assertSame('Štart', Preklad::zluc('Štart', 5));
    }

    public function testVyplneneEnPrebijeSk(): void
    {
        self::assertSame('Start', Preklad::zluc('Štart', 'Start'));
    }

    public function testCisloSaNeprepisuje(): void
    {
        self::assertSame(2, Preklad::zluc(2, 'two'));
        self::assertNull(Preklad::zluc(null, 'x'));
        self::assertTrue(Preklad::zluc(true, 'x'));
    }

    public function testObjektPrepisujeLenZnameKluce(): void
    {
        $sk = ['nazov' => 'Beh', 'popis' => 'Opis', 'gpx' => 'a'];
        $en = ['popis' => 'Description', 'gpx' => '', 'cudzi' => 'x'];
        self::assertSame(['nazov' => 'Beh', 'popis' => 'Description', 'gpx' => 'a'], Preklad::zluc($sk, $en));
    }

    public function testZoznamPodlaIndexuAChybajuceEnOstanuSk(): void
    {
        $sk = [['hodnota' => '31,6', 'popis' => 'km'], ['hodnota' => '5 h', 'popis' => 'časový limit'], ['hodnota' => '150', 'popis' => 'bežcov']];
        $en = [['popis' => 'km'], ['popis' => 'time limit']];
        self::assertSame([
            ['hodnota' => '31,6', 'popis' => 'km'],
            ['hodnota' => '5 h', 'popis' => 'time limit'],
            ['hodnota' => '150', 'popis' => 'bežcov'],
        ], Preklad::zluc($sk, $en));
    }

    public function testDlhsiEnZoznamSaOrezeNaSk(): void
    {
        self::assertSame([['a' => 'y']], Preklad::zluc([['a' => 'x']], [['a' => 'y'], ['a' => 'z']]));
    }

    public function testPrazdneEnObjektyAZoznamyDajuSk(): void
    {
        $sk = ['a' => 'x', 'l' => [['b' => 'y']]];
        self::assertSame($sk, Preklad::zluc($sk, []));
        self::assertSame($sk, Preklad::zluc($sk, ['l' => []]));
        self::assertSame($sk, Preklad::zluc($sk, null));
    }

    public function testPretekyPodlaSlugu(): void
    {
        $sk = [
            ['slug' => 'hreben', 'nazov' => 'Beh', 'popis' => 'Opis', 'cisla' => [['hodnota' => '1', 'popis' => 'km']]],
            ['slug' => 'umirak', 'nazov' => 'Umrák', 'popis' => 'Opis 2', 'cisla' => []],
        ];
        $en = [
            ['slug' => 'hreben', 'popis' => 'Description', 'cisla' => [['popis' => 'kilometres']]],
            ['slug' => 'neznamy', 'popis' => 'zle'],
        ];
        self::assertSame([
            ['slug' => 'hreben', 'nazov' => 'Beh', 'popis' => 'Description', 'cisla' => [['hodnota' => '1', 'popis' => 'kilometres']]],
            ['slug' => 'umirak', 'nazov' => 'Umrák', 'popis' => 'Opis 2', 'cisla' => []],
        ], Preklad::zlucPreteky($sk, $en));
        self::assertSame($sk, Preklad::zlucPreteky($sk, []));
    }
}

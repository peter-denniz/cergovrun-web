<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Obsah\Galeria;
use Cergovrun\Obsah\GaleriaDatum;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/** Dátumy fotiek v galérii bez databázy: určenie dátumu s náhradou, ručný dátum, filter roka, zoradenie. */
final class GaleriaDatumTest extends TestCase
{
    private function teraz(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-28 10:00:00');
    }

    public function testRucnyDenAjehoValidacia(): void
    {
        self::assertSame(['2026-10-24', null], GaleriaDatum::overDen('2026-10-24', $this->teraz()));
        self::assertSame(['2026-10-24', null], GaleriaDatum::overDen(' 24. 10. 2026 ', $this->teraz()));
        self::assertSame(['2026-01-05', null], GaleriaDatum::overDen('5.1.2026', $this->teraz()));
        self::assertSame(['2026-11-29', null], GaleriaDatum::overDen('2026-11-29', $this->teraz()), 'o deň dopredu kvôli časovým pásmam');
        self::assertSame([null, null], GaleriaDatum::overDen('', $this->teraz()), 'prázdne = bez ručného dátumu');
        self::assertSame([null, null], GaleriaDatum::overDen('   ', $this->teraz()));
        foreach (['2026-02-30', '31. 4. 2026', '2026-13-01', '2026-11-30', '2099-01-01', '1989-12-31', 'abc', '2026-10', '24-10-2026', "2026-10-24\n<b>"] as $zly) {
            [$den, $chyba] = GaleriaDatum::overDen($zly, $this->teraz());
            self::assertNull($den, $zly);
            self::assertStringStartsWith('Dátum musí byť v tvare', (string) $chyba, $zly);
        }
    }

    public function testNahradaDatumuPodlaPoradia(): void
    {
        $f = '2025-08-15 14:03:22';
        $n = '2026-11-01 09:00:00';
        self::assertSame(['datum' => '2023-01-01', 'zdroj' => 'rucne'], GaleriaDatum::urci('2023-01-01', $f, '2024-05-01', $n));
        self::assertSame(['datum' => $f, 'zdroj' => 'fotenie'], GaleriaDatum::urci(null, $f, '2024-05-01', $n));
        self::assertSame(['datum' => '2024-05-01', 'zdroj' => 'album'], GaleriaDatum::urci(null, null, '2024-05-01', $n));
        self::assertSame(['datum' => $n, 'zdroj' => 'nahratie'], GaleriaDatum::urci(null, null, null, $n));
        self::assertSame(['datum' => null, 'zdroj' => null], GaleriaDatum::urci(null, null, null, null));
        self::assertSame(['datum' => $n, 'zdroj' => 'nahratie'], GaleriaDatum::urci('zle', '', null, $n), 'zlý dátum sa preskočí');
    }

    public function testRokPlatnostAZobrazenie(): void
    {
        self::assertSame('2025', GaleriaDatum::rok('2025-08-15 14:03:22'));
        self::assertSame('2025', GaleriaDatum::rok('2025-08-15'));
        self::assertNull(GaleriaDatum::rok(null));
        self::assertNull(GaleriaDatum::rok('2025-02-30'));
        self::assertNull(GaleriaDatum::rok('2025'));
        self::assertSame('15. 8. 2025 14:03', GaleriaDatum::sk('2025-08-15 14:03:22'));
        self::assertSame('15. 8. 2025', GaleriaDatum::sk('2025-08-15'));
        self::assertSame('15. 8. 2025', GaleriaDatum::sk('2025-08-15 00:00:00'));
    }

    public function testFilterRokaAZoradenieZAdresy(): void
    {
        self::assertSame('2025', GaleriaDatum::filterRoka('2025'));
        self::assertSame('bez', GaleriaDatum::filterRoka('bez'));
        foreach (['', '25', '20255', 'x', '2025 ', "2025\n", '<b>'] as $zle) {
            self::assertSame('', GaleriaDatum::filterRoka($zle), $zle);
        }
        self::assertSame('najnovsie', GaleriaDatum::zoradenie('najnovsie', ['vlastne', 'najnovsie', 'najstarsie']));
        self::assertSame('vlastne', GaleriaDatum::zoradenie('nahratie', ['vlastne', 'najnovsie', 'najstarsie']));
        self::assertSame('vlastne', GaleriaDatum::zoradenie('', ['vlastne', 'najnovsie']));
    }

    public function testRokyFilterAZoradenie(): void
    {
        $d = ['2024-01-10', '2026-05-05 10:00:00', null, '2025-03-03', '2026-05-05 08:00:00', 'zle'];
        self::assertSame(['2026' => 2, '2025' => 1, '2024' => 1, 'bez' => 2], GaleriaDatum::roky($d));
        self::assertSame(['2025' => 1], GaleriaDatum::roky(['2025-01-01']), 'bez dátumu sa nezobrazí, ak nie je');
        self::assertSame([], GaleriaDatum::roky([]));
        self::assertTrue(GaleriaDatum::vyhovuje('2026-05-05', ''));
        self::assertTrue(GaleriaDatum::vyhovuje(null, ''));
        self::assertTrue(GaleriaDatum::vyhovuje('2026-05-05', '2026'));
        self::assertFalse(GaleriaDatum::vyhovuje('2026-05-05', '2025'));
        self::assertFalse(GaleriaDatum::vyhovuje(null, '2025'));
        self::assertTrue(GaleriaDatum::vyhovuje(null, 'bez'));
        self::assertFalse(GaleriaDatum::vyhovuje('2026-05-05', 'bez'));

        // najnovšie: podľa dátumu aj času, rovnaký dátum = pôvodné poradie, bez dátumu vždy na konci
        self::assertSame([1, 4, 3, 0, 2, 5], GaleriaDatum::poradie($d, 'najnovsie'));
        self::assertSame([0, 3, 4, 1, 2, 5], GaleriaDatum::poradie($d, 'najstarsie'));
        self::assertSame([0, 1, 2, 3, 4, 5], GaleriaDatum::poradie($d, 'vlastne'));
        self::assertSame([0, 1, 2, 3, 4, 5], GaleriaDatum::poradie($d, 'nahratie'));
        self::assertSame([], GaleriaDatum::poradie([], 'najnovsie'));
        self::assertSame([0, 1], GaleriaDatum::poradie(['2025-01-01', '2025-01-01'], 'najnovsie'), 'stabilne');
    }

    public function testOverFotkyZapisujeDatumLenKedJeZnamyAJeSpatneKompatibilne(): void
    {
        $povolene = ['galeria/a.jpg', 'media/x-1920.jpg'];
        $f = ['subor' => 'galeria/a.jpg', 'popis' => 'Popis', 'titulok' => '', 'vyrez' => ''];
        // staré dáta: žiadne polia datum, rovnaký tvar ako doteraz
        [$von, $chyby] = Galeria::overFotky([$f], $povolene, [], null, $this->teraz());
        self::assertSame([], $chyby);
        self::assertSame([$f], $von);
        // album s dátumom
        [$von] = Galeria::overFotky([$f], $povolene, [], '2024-05-01', $this->teraz());
        self::assertSame($f + ['datum' => '2024-05-01', 'datum_zdroj' => 'album'], $von[0]);
        // fotka z knižnice: fotenie pred albumom, nahratie až po albume
        $media = ['media/x-1920.jpg' => ['fotenie' => '2025-08-15 14:03:22', 'nahrate' => '2026-11-01 09:00:00']];
        $x = ['subor' => 'media/x-1920.jpg', 'popis' => 'X', 'titulok' => 'T', 'vyrez' => '50% 50%'];
        [$von] = Galeria::overFotky([$x], $povolene, $media, '2024-05-01', $this->teraz());
        self::assertSame($x + ['datum' => '2025-08-15 14:03:22', 'datum_zdroj' => 'fotenie'], $von[0]);
        $media['media/x-1920.jpg']['fotenie'] = null;
        [$von] = Galeria::overFotky([$x], $povolene, $media, null, $this->teraz());
        self::assertSame($x + ['datum' => '2026-11-01 09:00:00', 'datum_zdroj' => 'nahratie'], $von[0]);
        // ručný dátum, zlý ručný dátum
        [$von, $chyby] = Galeria::overFotky([$x + ['datum_rucne' => '3. 2. 2022']], $povolene, $media, null, $this->teraz());
        self::assertSame([], $chyby);
        self::assertSame($x + ['datum' => '2022-02-03', 'datum_zdroj' => 'rucne'], $von[0]);
        [$von, $chyby] = Galeria::overFotky([$f, $x + ['datum_rucne' => '2099-01-01']], $povolene, $media, null, $this->teraz());
        self::assertSame([1], array_keys($chyby));
        self::assertSame('2099-01-01', $von[1]['datum'], 'zlý text ostane vo formulári na opravu');
    }
}

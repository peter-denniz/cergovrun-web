<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Web;
use Cergovrun\Media\Limity;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Limity nahrávania (správy v MB z ini), prekročenie post_max_size a validácia dátumu fotenia. Bez DB. */
final class LimityTest extends TestCase
{
    public function testBajtyZIni(): void
    {
        self::assertSame(2 * 1024 * 1024, Limity::bajty('2M'));
        self::assertSame(8 * 1024 * 1024, Limity::bajty('8m'));
        self::assertSame(1 << 30, Limity::bajty('1G'));
        self::assertSame(512 * 1024, Limity::bajty('512K'));
        self::assertSame(1000, Limity::bajty('1000'));
        self::assertSame(PHP_INT_MAX, Limity::bajty('-1'));
        self::assertSame(PHP_INT_MAX, Limity::bajty(''));
    }

    public function testNajvacsiaFotkaJeNajmensieZLimitov(): void
    {
        self::assertSame(2 * 1024 * 1024, Limity::najvacsiaFotka(20 * 1024 * 1024, '2M', '8M'));
        self::assertSame(6 * 1024 * 1024, Limity::najvacsiaFotka(20 * 1024 * 1024, '32M', '6M'));
        self::assertSame(20 * 1024 * 1024, Limity::najvacsiaFotka(20 * 1024 * 1024, '64M', '64M'));
    }

    public function testMbVSlovenskomZapise(): void
    {
        self::assertSame('2 MB', Limity::mb(2 * 1024 * 1024));
        self::assertSame('1,5 MB', Limity::mb(1572864));
        self::assertSame('512 KB', Limity::mb(512 * 1024));
        self::assertSame('bez limitu', Limity::mb(PHP_INT_MAX));
    }

    public function testChybaNahratiaMaLimitVMb(): void
    {
        self::assertNull(Limity::chybaNahratia(UPLOAD_ERR_OK));
        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $kod) {
            $s = (string) Limity::chybaNahratia($kod, '2M');
            self::assertStringContainsString('najviac 2 MB na súbor', $s);
            self::assertStringContainsString('Zmenšite fotku', $s);
        }
        self::assertStringContainsString('nenahral celý', (string) Limity::chybaNahratia(UPLOAD_ERR_PARTIAL));
        self::assertStringContainsString('dočasný priečinok', (string) Limity::chybaNahratia(UPLOAD_ERR_NO_TMP_DIR));
    }

    public function testSpravaPriPrekroceniPostMaxSizeUvadzaLimitAVelkost(): void
    {
        $s = Limity::spravaPrekrocenia(25 * 1024 * 1024, '8M');
        self::assertStringContainsString('spolu 25 MB', $s);
        self::assertStringContainsString('najviac 8 MB', $s);
        self::assertStringContainsString('menej fotiek naraz', $s);
    }

    public function testPrazdnePostAFilesPriNenulovomContentLengthJePrekrocenie(): void
    {
        self::assertTrue(Web::prekrocilLimit('POST', [], [], 30_000_000));
        self::assertFalse(Web::prekrocilLimit('POST', [], [], 0));
        self::assertFalse(Web::prekrocilLimit('POST', ['csrf' => 'x'], [], 100));
        self::assertFalse(Web::prekrocilLimit('POST', [], ['fotky' => []], 100));
        self::assertFalse(Web::prekrocilLimit('GET', [], [], 100));
    }

    /** @return array<string, array{0:string, 1:?string}> */
    public static function datumy(): array
    {
        return [
            'platný' => ['2025-08-15 14:03:22', '2025-08-15 14:03:22'],
            'EXIF s dvojbodkami' => ['2025:08:15 14:03:22', '2025-08-15 14:03:22'],
            'ISO s T' => ['2025-08-15T14:03:22', '2025-08-15 14:03:22'],
            'okolité medzery' => [' 2025-08-15 14:03:22 ', '2025-08-15 14:03:22'],
            'prázdny' => ['', null],
            'text' => ['včera', null],
            'bez času' => ['2025-08-15', null],
            'mesiac 13' => ['2025-13-01 10:00:00', null],
            '30. február' => ['2025-02-30 10:00:00', null],
            'hodina 24' => ['2025-08-15 24:00:00', null],
            'minúta 60' => ['2025-08-15 10:60:00', null],
            'nuly z fotoaparátu' => ['0000:00:00 00:00:00', null],
            'pred rokom 1990' => ['1989-12-31 23:59:59', null],
            'prvý povolený' => ['1990-01-01 00:00:00', '1990-01-01 00:00:00'],
            'zajtra (časové pásmo)' => ['2026-11-29 09:00:00', '2026-11-29 09:00:00'],
            'o dva dni' => ['2026-11-30 11:00:00', null],
            'rok 2999' => ['2999-01-01 00:00:00', null],
            'SQL injekcia' => ["2025-08-15 14:03:22'; DROP TABLE x;--", null],
            'nový riadok na konci' => ["2025-08-15 14:03:22\n", '2025-08-15 14:03:22'],
        ];
    }

    #[DataProvider('datumy')]
    public function testOverDatum(string $vstup, ?string $ocakavane): void
    {
        self::assertSame($ocakavane, Limity::overDatum($vstup, new DateTimeImmutable('2026-11-28 10:00:00')));
    }
}

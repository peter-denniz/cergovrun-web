<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Media\Rozmery;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Krok 6: rozmery variantov fotky (Rozmery napísal Qwen, vstupy a výstupy sú zo zadania). */
final class RozmeryTest extends TestCase
{
    public function testOrientacia(): void
    {
        self::assertSame([4000, 3000], Rozmery::poOrientacii(4000, 3000, 1));
        self::assertSame([3000, 4000], Rozmery::poOrientacii(4000, 3000, 6));
        self::assertSame([3000, 4000], Rozmery::poOrientacii(4000, 3000, 8));
        self::assertSame([4000, 3000], Rozmery::poOrientacii(4000, 3000, 3));
        self::assertSame([20, 10], Rozmery::poOrientacii(10, 20, 5));
        self::assertSame([10, 20], Rozmery::poOrientacii(10, 20, 0));
    }

    public function testVarianty(): void
    {
        self::assertSame([[480, 360], [960, 720], [1920, 1440]], Rozmery::varianty(4000, 3000));
        self::assertSame([[480, 960], [960, 1920], [1200, 2400]], Rozmery::varianty(1200, 2400));
        self::assertSame([[480, 320], [960, 640]], Rozmery::varianty(960, 640));
        self::assertSame([[300, 200]], Rozmery::varianty(300, 200));
        self::assertSame([[480, 250], [960, 500], [1920, 999]], Rozmery::varianty(1921, 1000));
        self::assertSame([[480, 1], [960, 1], [1920, 1]], Rozmery::varianty(5000, 3));
        self::assertSame([[480, 240], [960, 480]], Rozmery::varianty(1000, 500, [960, 480, 960]));
    }

    public function testNeplatneRozmery(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Rozmery::varianty(0, 10);
    }

    public function testPrazdneSirky(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Rozmery::varianty(10, 10, []);
    }

    public function testHlavny(): void
    {
        self::assertSame([960, 720], Rozmery::hlavny([[480, 360], [960, 720], [1920, 1440]]));
        self::assertSame([300, 200], Rozmery::hlavny([[300, 200]]));
        self::assertSame([700, 467], Rozmery::hlavny([[480, 320], [700, 467]], 960));
        self::assertSame([1200, 800], Rozmery::hlavny([[1200, 800], [1920, 1280]], 960));
    }
}

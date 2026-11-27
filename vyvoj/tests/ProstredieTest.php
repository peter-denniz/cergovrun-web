<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Prostredie;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProstredieTest extends TestCase
{
    public function testDostupneRozsireniePrejde(): void
    {
        Prostredie::over(['pdo_mysql', 'mbstring']);
        $this->addToAssertionCount(1);
    }

    public function testChybajuceRozsirenieJasnaChyba(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Chýba PHP rozšírenie: neexistujuce_rozsirenie');
        Prostredie::over(['mbstring', 'neexistujuce_rozsirenie']);
    }

    public function testWebVyzadujeSodium(): void
    {
        self::assertContains('sodium', Prostredie::WEB);
    }
}

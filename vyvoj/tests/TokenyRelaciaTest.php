<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Admin\Relacia;
use Cergovrun\Admin\Tokeny;
use InvalidArgumentException;

final class TokenyRelaciaTest extends DbTestCase
{
    private Tokeny $tokeny;
    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokeny = new Tokeny($this->db, $this->hodiny());
        $this->id = (new Pouzivatelia($this->db))->vytvor('jana@example.sk', 'Jana', 'redaktor');
    }

    public function testTokenSaDaPouzitLenRaz(): void
    {
        $t = $this->tokeny->vydaj($this->id, 'obnova');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $t);
        self::assertSame($this->id, $this->tokeny->over($t, 'obnova'));
        self::assertSame($this->id, $this->tokeny->over($t, 'obnova'), 'over() token nespotrebuje');
        self::assertSame($this->id, $this->tokeny->pouzi($t, 'obnova'));
        self::assertNull($this->tokeny->pouzi($t, 'obnova'));
        self::assertNull($this->tokeny->over($t, 'obnova'));
    }

    public function testTokenPlatiHodinu(): void
    {
        $t = $this->tokeny->vydaj($this->id, 'pozvanka');
        $this->posun(3599);
        self::assertSame($this->id, $this->tokeny->over($t, 'pozvanka'));
        $this->posun(1);
        self::assertNull($this->tokeny->over($t, 'pozvanka'));
        self::assertNull($this->tokeny->pouzi($t, 'pozvanka'));
    }

    public function testTypTokenuSaMusiZhodovat(): void
    {
        $t = $this->tokeny->vydaj($this->id, 'pozvanka');
        self::assertNull($this->tokeny->over($t, 'obnova'));
        self::assertNull($this->tokeny->pouzi($t, 'obnova'));
        $this->expectException(InvalidArgumentException::class);
        $this->tokeny->over($t, 'iny');
    }

    public function testNovyTokenZrusiStaryNepouzity(): void
    {
        $stary = $this->tokeny->vydaj($this->id, 'obnova');
        $pozvanka = $this->tokeny->vydaj($this->id, 'pozvanka');
        $novy = $this->tokeny->vydaj($this->id, 'obnova');
        self::assertNull($this->tokeny->over($stary, 'obnova'));
        self::assertSame($this->id, $this->tokeny->over($novy, 'obnova'));
        self::assertSame($this->id, $this->tokeny->over($pozvanka, 'pozvanka'), 'iný typ ostáva');
    }

    public function testVDbJeLenHashTokenu(): void
    {
        $t = $this->tokeny->vydaj($this->id, 'obnova');
        $riadok = $this->db->query('SELECT * FROM adm_tokeny')->fetch();
        self::assertSame(hash('sha256', $t), $riadok['token_hash']);
        self::assertNotContains($t, array_map('strval', $riadok));
        self::assertSame('2026-11-28 11:00:00', $riadok['plati_do']);
    }

    public function testNeplatnyTvarTokenu(): void
    {
        $t = $this->tokeny->vydaj($this->id, 'obnova');
        self::assertNull($this->tokeny->over(strtoupper($t), 'obnova'));
        self::assertNull($this->tokeny->over($t . "\n", 'obnova'));
        self::assertNull($this->tokeny->over('', 'obnova'));
        self::assertNull($this->tokeny->pouzi(hash('sha256', $t), 'obnova'), 'hash z DB nie je token');
    }

    public function testRelaciaPrihlasenieMeniIdACsrf(): void
    {
        $data = [];
        $regeneracie = 0;
        $r = new Relacia($data, function () use (&$regeneracie): void {
            $regeneracie++;
        }, $this->hodiny());
        $csrfPred = $r->csrfToken();
        self::assertNull($r->prihlaseny());
        $r->prihlas(['id' => 7, 'relacia_verzia' => 3]);
        self::assertSame(1, $regeneracie);
        self::assertSame(['id' => 7, 'verzia' => 3], $r->prihlaseny());
        self::assertNotSame($csrfPred, $r->csrfToken());
        self::assertSame(7, $data['pouzivatel_id'], 'relácia zapisuje do odovzdaného poľa');
        $r->odhlas();
        self::assertSame(2, $regeneracie);
        self::assertNull($r->prihlaseny());
    }

    public function testRelaciaVyprsiPo30MinutachNecinnosti(): void
    {
        $data = [];
        $r = new Relacia($data, static function (): void {
        }, $this->hodiny());
        $r->prihlas(['id' => 7, 'relacia_verzia' => 0]);
        $this->posun(29 * 60);
        self::assertNotNull($r->prihlaseny(), 'aktivita posunie čas');
        $this->posun(30 * 60);
        self::assertNotNull($r->prihlaseny());
        $this->posun(30 * 60 + 1);
        self::assertNull($r->prihlaseny());
        self::assertStringContainsString('nečinnosti', (string) $r->vezmiSpravu());
    }

    public function testCsrfOverenie(): void
    {
        $data = [];
        $r = new Relacia($data, static function (): void {
        }, $this->hodiny());
        self::assertFalse($r->overCsrf('cokolvek'), 'bez tokenu v relácii');
        $t = $r->csrfToken();
        self::assertSame($t, $r->csrfToken(), 'token je v relácii stály');
        self::assertTrue($r->overCsrf($t));
        self::assertFalse($r->overCsrf(''));
        self::assertFalse($r->overCsrf(null));
        self::assertFalse($r->overCsrf([$t]));
        self::assertFalse($r->overCsrf(substr($t, 0, -1) . 'x'));
    }
}

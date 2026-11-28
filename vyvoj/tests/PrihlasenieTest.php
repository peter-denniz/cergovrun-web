<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Blokovanie;
use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Admin\Prihlasenie;
use Cergovrun\Admin\StavPrihlasenia;

final class PrihlasenieTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private Pouzivatelia $pouzivatelia;
    private Prihlasenie $prihlasenie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pouzivatelia = new Pouzivatelia($this->db);
        $this->prihlasenie = new Prihlasenie(
            $this->pouzivatelia,
            new Blokovanie($this->db, $this->hodiny()),
            str_repeat('ab', 32),
            $this->hodiny(),
        );
        $this->pouzivatelia->vytvor('Jana@Example.sk', 'Jana', 'redaktor', Hesla::hash(self::HESLO));
        $this->pouzivatelia->vytvor('admin@example.sk', 'Admin', 'admin', Hesla::hash(self::HESLO));
    }

    public function testSpravneHesloPrihlasiAEmailBezOhladuNaVelkostPismen(): void
    {
        $v = $this->prihlasenie->prihlas('  JANA@example.SK ', self::HESLO, '10.0.0.1');
        self::assertSame(StavPrihlasenia::Ok, $v->stav);
        self::assertSame('jana@example.sk', $v->pouzivatel['email']);
        self::assertSame('2026-11-28 10:00:00', $v->pouzivatel['posledne_prihlasenie']);
    }

    public function testZleHesloANeznamyEmailDavajuRovnakuOdpoved(): void
    {
        self::assertSame(StavPrihlasenia::Zle, $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.0.1')->stav);
        self::assertSame(StavPrihlasenia::Zle, $this->prihlasenie->prihlas('nikto@example.sk', self::HESLO, '10.0.0.1')->stav);
    }

    public function testPatZlychPokusovZablokujeAjSpravneHeslo(): void
    {
        for ($i = 0; $i < 4; $i++) {
            self::assertSame(StavPrihlasenia::Zle, $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.0.' . $i)->stav);
        }
        // Piaty zlý pokus z inej IP: blokuje sa podľa e-mailu.
        self::assertSame(StavPrihlasenia::Zle, $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.0.9')->stav);
        $v = $this->prihlasenie->prihlas('jana@example.sk', self::HESLO, '10.9.9.9');
        self::assertSame(StavPrihlasenia::Blokovane, $v->stav);
        self::assertSame('2026-11-28 10:15:00', $v->blokovaneDo?->format('Y-m-d H:i:s'));
        // Iný účet blokovaný nie je.
        self::assertSame(StavPrihlasenia::Ok, $this->prihlasenie->prihlas('admin@example.sk', self::HESLO, '10.9.9.9')->stav);
    }

    public function testBlokovanieTrva15MinutANepredlzujeSa(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.0.1');
        }
        $this->posun(14 * 60);
        // Pokus počas blokovania blokovanie nepredĺži.
        self::assertSame(StavPrihlasenia::Blokovane, $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.0.1')->stav);
        $this->posun(59);
        self::assertSame(StavPrihlasenia::Blokovane, $this->prihlasenie->prihlas('jana@example.sk', self::HESLO, '10.0.0.1')->stav);
        $this->posun(1);
        self::assertSame(StavPrihlasenia::Ok, $this->prihlasenie->prihlas('jana@example.sk', self::HESLO, '10.0.0.1')->stav);
    }

    public function testBlokovaniePodlaIpCezRozneEmaily(): void
    {
        foreach (['a@x.sk', 'b@x.sk', 'c@x.sk', 'd@x.sk', 'e@x.sk'] as $email) {
            $this->prihlasenie->prihlas($email, 'zle', '192.0.2.7');
        }
        self::assertSame(StavPrihlasenia::Blokovane, $this->prihlasenie->prihlas('jana@example.sk', self::HESLO, '192.0.2.7')->stav);
        self::assertSame(StavPrihlasenia::Ok, $this->prihlasenie->prihlas('jana@example.sk', self::HESLO, '192.0.2.8')->stav);
    }

    public function testStarePokusyMimoOknaSaNepocitaju(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.0.1');
        }
        $this->posun(15 * 60 + 1);
        $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.0.1');
        self::assertSame(StavPrihlasenia::Ok, $this->prihlasenie->prihlas('jana@example.sk', self::HESLO, '10.0.0.1')->stav);
    }

    public function testUspesnePrihlasenieVynulujePocitadloEmailu(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.0.' . $i);
        }
        self::assertSame(StavPrihlasenia::Ok, $this->prihlasenie->prihlas('jana@example.sk', self::HESLO, '10.0.1.1')->stav);
        for ($i = 0; $i < 4; $i++) {
            $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.2.' . $i);
        }
        self::assertSame(StavPrihlasenia::Ok, $this->prihlasenie->prihlas('jana@example.sk', self::HESLO, '10.0.1.1')->stav);
    }

    public function testOdtlacokIpNieJeVDbAkoText(): void
    {
        $this->prihlasenie->prihlas('jana@example.sk', 'zle', '203.0.113.5');
        $kluce = $this->db->query('SELECT kluc FROM adm_prihlasenia')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(2, $kluce);
        foreach ($kluce as $k) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $k);
            self::assertStringNotContainsString('203.0.113.5', $k);
        }
    }

    public function testZablokovanyUcetANeaktivovanyUcetSaNeprihlasia(): void
    {
        $jana = $this->pouzivatelia->najdiPodlaEmailu('jana@example.sk');
        $this->pouzivatelia->nastavZablokovanie((int) $jana['id'], true);
        self::assertSame(StavPrihlasenia::ZablokovanyUcet, $this->prihlasenie->prihlas('jana@example.sk', self::HESLO, '10.0.0.1')->stav);
        // Zlé heslo k zablokovanému účtu neprezradí zablokovanie.
        self::assertSame(StavPrihlasenia::Zle, $this->prihlasenie->prihlas('jana@example.sk', 'zle', '10.0.0.1')->stav);

        $this->pouzivatelia->vytvor('novy@example.sk', '', 'redaktor');
        self::assertSame(StavPrihlasenia::Zle, $this->prihlasenie->prihlas('novy@example.sk', '', '10.0.0.1')->stav);
    }

    public function testStaryHashSaPriPrihlaseniPrehashuje(): void
    {
        $id = $this->pouzivatelia->vytvor('stary@example.sk', '', 'redaktor', password_hash(self::HESLO, PASSWORD_BCRYPT));
        self::assertSame(StavPrihlasenia::Ok, $this->prihlasenie->prihlas('stary@example.sk', self::HESLO, '10.0.0.1')->stav);
        self::assertStringStartsWith('$argon2id$', (string) $this->pouzivatelia->najdi($id)['heslo_hash']);
    }
}

<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Aplikacia;
use Cergovrun\Admin\Blokovanie;
use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\Odpoved;
use Cergovrun\Admin\Posta;
use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Admin\Poziadavka;
use Cergovrun\Admin\Prihlasenie;
use Cergovrun\Admin\Relacia;
use Cergovrun\Admin\SuborovaPosta;
use Cergovrun\Admin\Tokeny;
use Cergovrun\Admin\Web;
use Cergovrun\Migracie;

/** Celé toky cez Aplikacia::spracuj: CSRF, roly pri akciách, pozvánka, obnova hesla, odhlásenie. */
final class AplikaciaTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';

    /** @var array<string, mixed> */
    private array $relaciaData = [];
    private Pouzivatelia $pouzivatelia;
    /** @var list<array{string, string, string}> */
    private array $posta = [];
    private int $hlavnyId;
    private ?Migracie $migracie = null;
    private ?string $priecinokMigracii = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pouzivatelia = new Pouzivatelia($this->db);
        $this->hlavnyId = $this->pouzivatelia->vytvor('sef@example.sk', 'Šéf', 'hlavny_admin', Hesla::hash(self::HESLO));
        $this->pouzivatelia->vytvor('redaktor@example.sk', 'Red', 'redaktor', Hesla::hash(self::HESLO));
        $this->posta = [];
        $this->relaciaData = [];
    }

    private function app(): Aplikacia
    {
        $posta = new class ($this->posta) implements Posta {
            /** @param list<array{string, string, string}> $schranka */
            public function __construct(private array &$schranka)
            {
            }

            public function posli(string $komu, string $predmet, string $text): void
            {
                $this->schranka[] = [$komu, $predmet, $text];
            }
        };
        $relacia = new Relacia($this->relaciaData, static function (): void {
        }, $this->hodiny());
        return new Aplikacia(
            $this->pouzivatelia,
            new Prihlasenie($this->pouzivatelia, new Blokovanie($this->db, $this->hodiny()), str_repeat('cd', 32), $this->hodiny()),
            new Tokeny($this->db, $this->hodiny()),
            $relacia,
            $posta,
            self::URL,
            $this->hodiny(),
            migracie: $this->migracie,
        );
    }

    /** @param array<string, string> $get */
    private function get(string $akcia, array $get = []): Odpoved
    {
        return $this->app()->spracuj(new Poziadavka('GET', ['a' => $akcia] + $get, [], '10.0.0.1'));
    }

    /** @param array<string, string> $post */
    private function post(string $akcia, array $post, bool $sCsrf = true): Odpoved
    {
        if ($sCsrf) {
            $post['csrf'] = (string) ($this->relaciaData['csrf'] ?? '');
        }
        return $this->app()->spracuj(new Poziadavka('POST', ['a' => $akcia], $post, '10.0.0.1'));
    }

    private function prihlas(string $email, string $heslo = self::HESLO): Odpoved
    {
        $this->get('prihlasenie');
        return $this->post('prihlasenie', ['email' => $email, 'heslo' => $heslo]);
    }

    private function odkazZPosty(string $akcia): string
    {
        self::assertNotEmpty($this->posta, 'žiadny e-mail');
        $text = end($this->posta)[2];
        self::assertSame(1, preg_match('#' . preg_quote(self::URL, '#') . '\?a=' . $akcia . '&t=([0-9a-f]{64})#', $text, $m), $text);
        return $m[1];
    }

    public function testPrihlasenieBezCsrfJeOdmietnute(): void
    {
        $this->get('prihlasenie');
        $o = $this->post('prihlasenie', ['email' => 'sef@example.sk', 'heslo' => self::HESLO], sCsrf: false);
        self::assertSame(403, $o->status);
        self::assertArrayNotHasKey('pouzivatel_id', $this->relaciaData);
        $o = $this->app()->spracuj(new Poziadavka('POST', ['a' => 'prihlasenie'],
            ['email' => 'sef@example.sk', 'heslo' => self::HESLO, 'csrf' => str_repeat('0', 64)], '10.0.0.1'));
        self::assertSame(403, $o->status);
    }

    public function testFormularPrihlaseniaMaCsrfABezpecnostneHlavicky(): void
    {
        $o = $this->get('prihlasenie');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('name="csrf" value="' . $this->relaciaData['csrf'] . '"', $o->telo);
        self::assertSame('DENY', $o->hlavicky['X-Frame-Options']);
        self::assertSame('no-referrer', $o->hlavicky['Referrer-Policy']);
        self::assertStringContainsString("frame-ancestors 'none'", $o->hlavicky['Content-Security-Policy']);
    }

    public function testPrihlasenieAOdhlasenie(): void
    {
        self::assertSame(303, $this->get('prehlad')->status, 'bez prihlásenia presmeruje');
        $o = $this->prihlas('sef@example.sk');
        self::assertSame(303, $o->status);
        self::assertSame('/admin/', $o->hlavicky['Location']);
        $o = $this->get('prehlad');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('Šéf', $o->telo);

        self::assertSame(405, $this->get('odhlasenie')->status, 'odhlásenie len cez POST');
        $o = $this->post('odhlasenie', []);
        self::assertSame('/admin/?a=prihlasenie', $o->hlavicky['Location']);
        self::assertSame(303, $this->get('prehlad')->status);
    }

    public function testZleHesloABlokovanieCezWeb(): void
    {
        $o = $this->prihlas('sef@example.sk', 'zle');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('Nesprávny e-mail alebo heslo.', $o->telo);
        for ($i = 0; $i < 4; $i++) {
            $this->prihlas('sef@example.sk', 'zle');
        }
        $o = $this->prihlas('sef@example.sk');
        self::assertSame(429, $o->status);
        self::assertStringContainsString('15 minút', $o->telo);
    }

    public function testRedaktorNesmieSpravovatPouzivatelov(): void
    {
        $this->prihlas('redaktor@example.sk');
        self::assertSame(200, $this->get('prehlad')->status);
        self::assertSame(403, $this->get('pouzivatelia')->status);
        $o = $this->post('pozvat', ['email' => 'zly@example.sk', 'meno' => '', 'rola' => 'hlavny_admin']);
        self::assertSame(403, $o->status);
        self::assertNull($this->pouzivatelia->najdiPodlaEmailu('zly@example.sk'));
        $red = $this->pouzivatelia->najdiPodlaEmailu('redaktor@example.sk');
        self::assertSame(403, $this->post('rola', ['id' => (string) $this->hlavnyId, 'rola' => 'redaktor'])->status);
        self::assertSame('redaktor', $this->pouzivatelia->najdi((int) $red['id'])['rola']);
    }

    public function testPozvankaNastaviHesloAPouzivatelSaPrihlasi(): void
    {
        $this->prihlas('sef@example.sk');
        $o = $this->post('pozvat', ['email' => 'Nova@Example.sk', 'meno' => 'Nová', 'rola' => 'admin']);
        self::assertSame('/admin/?a=pouzivatelia', $o->hlavicky['Location']);
        self::assertSame('nova@example.sk', $this->posta[0][0]);
        $token = $this->odkazZPosty('pozvanka');
        self::assertStringContainsString('Pozvánka odoslaná', $this->get('pouzivatelia')->telo);
        $this->post('odhlasenie', []);

        $o = $this->get('pozvanka', ['t' => $token]);
        self::assertSame(200, $o->status);
        self::assertStringContainsString('nova@example.sk', $o->telo);
        $o = $this->post('pozvanka', ['t' => $token, 'heslo' => 'nove-heslo-77', 'heslo2' => 'ine-heslo-77']);
        self::assertStringContainsString('Heslá sa nezhodujú.', $o->telo);
        $o = $this->post('pozvanka', ['t' => $token, 'heslo' => 'nove-heslo-77', 'heslo2' => 'nove-heslo-77']);
        self::assertSame('/admin/?a=prihlasenie', $o->hlavicky['Location']);
        self::assertSame(410, $this->get('pozvanka', ['t' => $token])->status, 'pozvánka je jednorazová');

        self::assertSame(303, $this->prihlas('nova@example.sk', 'nove-heslo-77')->status);
        $o = $this->get('prehlad');
        self::assertStringContainsString('Nová', $o->telo);
        self::assertStringContainsString('Admin', $o->telo);
    }

    public function testPozvankaNaExistujucehoAktivnehoPouzivatelaSaNeposle(): void
    {
        $this->prihlas('sef@example.sk');
        $this->post('pozvat', ['email' => 'redaktor@example.sk', 'meno' => '', 'rola' => 'admin']);
        self::assertSame([], $this->posta);
        self::assertStringContainsString('už existuje', $this->get('pouzivatelia')->telo);
    }

    public function testObnovaHesla(): void
    {
        $o = $this->get('zabudnute');
        $this->post('zabudnute', ['email' => 'redaktor@example.sk']);
        $token = $this->odkazZPosty('obnova');
        $neznamy = $this->post('zabudnute', ['email' => 'nikto@example.sk']);
        self::assertCount(1, $this->posta, 'neznámy e-mail nič nepošle');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('Ak je e-mail zaregistrovaný', $neznamy->telo);

        // Druhá žiadosť do 5 minút e-mail nepošle (starý odkaz ostáva platný).
        $this->post('zabudnute', ['email' => 'redaktor@example.sk']);
        self::assertCount(1, $this->posta);

        $o = $this->post('obnova', ['t' => $token, 'heslo' => 'uplne-nove-1', 'heslo2' => 'uplne-nove-1']);
        self::assertSame(303, $o->status);
        self::assertStringContainsString('Nesprávny e-mail alebo heslo.', $this->prihlas('redaktor@example.sk')->telo, 'staré heslo neplatí');
        self::assertSame(303, $this->prihlas('redaktor@example.sk', 'uplne-nove-1')->status);
        $o = $this->post('obnova', ['t' => $token, 'heslo' => 'este-ine-12', 'heslo2' => 'este-ine-12']);
        self::assertSame(410, $o->status, 'odkaz sa nedá použiť druhýkrát');
    }

    public function testObnovaPoHodineNeplati(): void
    {
        $this->get('zabudnute');
        $this->post('zabudnute', ['email' => 'redaktor@example.sk']);
        $token = $this->odkazZPosty('obnova');
        $this->posun(3600);
        self::assertSame(410, $this->get('obnova', ['t' => $token])->status);
        self::assertSame(410, $this->post('obnova', ['t' => $token, 'heslo' => 'uplne-nove-1', 'heslo2' => 'uplne-nove-1'])->status);
    }

    public function testZmenaHeslaAleboZablokovanieOdhlasiOtvorenuRelaciu(): void
    {
        $this->prihlas('redaktor@example.sk');
        $red = $this->pouzivatelia->najdiPodlaEmailu('redaktor@example.sk');
        $relaciaRedaktora = $this->relaciaData;

        $this->relaciaData = [];
        $this->prihlas('sef@example.sk');
        $this->post('blokovat', ['id' => (string) $red['id'], 'zablokovat' => '1']);
        self::assertSame(1, (int) $this->pouzivatelia->najdi((int) $red['id'])['zablokovany']);

        $this->relaciaData = $relaciaRedaktora;
        self::assertSame(303, $this->get('prehlad')->status, 'zablokovaný používateľ je odhlásený');
        self::assertArrayNotHasKey('pouzivatel_id', $this->relaciaData);

        // Zmena hesla cez obnovu odhlási inú otvorenú reláciu toho istého používateľa.
        $this->relaciaData = [];
        $this->prihlas('sef@example.sk');
        $relaciaSefa = $this->relaciaData;
        $this->relaciaData = [];
        $this->get('zabudnute');
        $this->post('zabudnute', ['email' => 'sef@example.sk']);
        $token = $this->odkazZPosty('obnova');
        $this->post('obnova', ['t' => $token, 'heslo' => 'uplne-nove-1', 'heslo2' => 'uplne-nove-1']);
        $this->relaciaData = $relaciaSefa;
        self::assertSame(303, $this->get('prehlad')->status, 'po zmene hesla je stará relácia odhlásená');
    }

    public function testHlavnyAdminNemozeZablokovatAniZnizitSam(): void
    {
        $this->prihlas('sef@example.sk');
        $this->post('blokovat', ['id' => (string) $this->hlavnyId, 'zablokovat' => '1']);
        self::assertStringContainsString('Vlastný účet', $this->get('pouzivatelia')->telo);
        $this->post('rola', ['id' => (string) $this->hlavnyId, 'rola' => 'redaktor']);
        $h = $this->pouzivatelia->najdi($this->hlavnyId);
        self::assertSame('hlavny_admin', $h['rola']);
        self::assertSame(0, (int) $h['zablokovany']);
    }

    public function testZmenaRolyPlatiHnedAOdhlasiDotknutehoPouzivatela(): void
    {
        $this->prihlas('redaktor@example.sk');
        $red = $this->pouzivatelia->najdiPodlaEmailu('redaktor@example.sk');
        $relaciaRedaktora = $this->relaciaData;
        $this->relaciaData = [];
        $this->prihlas('sef@example.sk');
        $this->post('rola', ['id' => (string) $red['id'], 'rola' => 'admin']);
        self::assertSame('admin', $this->pouzivatelia->najdi((int) $red['id'])['rola']);
        $this->relaciaData = $relaciaRedaktora;
        self::assertSame(303, $this->get('prehlad')->status);
    }

    public function testNeznamaAkcia(): void
    {
        self::assertSame(404, $this->get('neexistuje')->status);
    }

    public function testSuborovaPostaZapiseDoSuboru(): void
    {
        $subor = sys_get_temp_dir() . '/cergovrun_posta_' . bin2hex(random_bytes(4)) . '/posta.txt';
        (new SuborovaPosta($subor))->posli('jana@example.sk', "Predmet\r\nBcc: zly@x.sk", 'Text');
        $obsah = (string) file_get_contents($subor);
        self::assertStringContainsString("Komu: jana@example.sk\nPredmet: Predmet  Bcc: zly@x.sk\n", $obsah);
        unlink($subor);
        rmdir(dirname($subor));
    }

    // --- Nespustené migrácie (oprava 0010/0011): jasná hláška a tlačidlo Aktualizovať databázu ---

    private const MIGRACIA_NAVYSE = '9999_lista_test.sql';

    protected function tearDown(): void
    {
        if ($this->priecinokMigracii !== null) {
            $this->db->exec('DROP TABLE IF EXISTS adm_test_migracia');
            $this->db->prepare('DELETE FROM adm_migracie WHERE nazov = ?')->execute([self::MIGRACIA_NAVYSE]);
            array_map('unlink', glob($this->priecinokMigracii . '/*') ?: []);
            @rmdir($this->priecinokMigracii);
            $this->priecinokMigracii = null;
        }
        parent::tearDown();
    }

    /** Skutočné migrácie + jedna navyše (nespustená); $zmen = obsah, ktorým sa prepíše 0001 (zmenený kontrolný súčet). */
    private function sMigraciou(?string $zmen = null): void
    {
        $this->priecinokMigracii = sys_get_temp_dir() . '/cergovrun_migr_app_' . bin2hex(random_bytes(5));
        mkdir($this->priecinokMigracii);
        foreach (glob(Migracie::predvolenyPriecinok() . '/*.sql') ?: [] as $s) {
            copy($s, $this->priecinokMigracii . '/' . basename($s));
        }
        if ($zmen !== null) {
            file_put_contents($this->priecinokMigracii . '/0001_adm_pouzivatelia.sql', $zmen);
        } else {
            file_put_contents($this->priecinokMigracii . '/' . self::MIGRACIA_NAVYSE, "CREATE TABLE adm_test_migracia (id INT) ENGINE=InnoDB;\n");
        }
        $this->migracie = new Migracie($this->db, $this->priecinokMigracii);
    }

    private function tabulkaExistuje(): bool
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
            . " AND table_name = 'adm_test_migracia'")->fetchColumn() === 1;
    }

    public function testBezChybajucichMigraciiFungujeNormalne(): void
    {
        $this->migracie = new Migracie($this->db, Migracie::predvolenyPriecinok());
        $this->prihlas('sef@example.sk');
        self::assertSame(200, $this->get('prehlad')->status);
    }

    public function testChybajucaMigraciaHlavnyAdminVidiZoznamATlacidlo(): void
    {
        $this->sMigraciou();
        self::assertSame(200, $this->get('prihlasenie')->status, 'prihlásenie funguje aj pri chýbajúcej migrácii');
        self::assertSame(303, $this->prihlas('sef@example.sk')->status);
        $o = $this->get('pouzivatelia');
        self::assertSame(503, $o->status);
        self::assertStringContainsString('Databáza potrebuje aktualizáciu (chýba: ' . self::MIGRACIA_NAVYSE . ')', $o->telo);
        self::assertStringContainsString('php app/migruj.php', $o->telo);
        self::assertStringContainsString('action="/admin/?a=migruj"', $o->telo);
        self::assertStringContainsString('Aktualizovať databázu</button>', $o->telo);
        self::assertStringContainsString('name="csrf"', $o->telo);
    }

    public function testChybajucaMigraciaOstatniVidiaLenKontaktujteSpravcu(): void
    {
        $this->sMigraciou();
        $this->prihlas('redaktor@example.sk');
        $o = $this->get('prehlad');
        self::assertSame(503, $o->status);
        self::assertStringContainsString('Kontaktujte správcu', $o->telo);
        self::assertStringNotContainsString(self::MIGRACIA_NAVYSE, $o->telo);
        self::assertStringNotContainsString('Aktualizovať databázu', $o->telo);
        self::assertSame(403, $this->post('migruj', [])->status);
        self::assertFalse($this->tabulkaExistuje());
    }

    public function testAktualizaciaBezCsrfJeOdmietnuta(): void
    {
        $this->sMigraciou();
        $this->prihlas('sef@example.sk');
        self::assertSame(403, $this->post('migruj', [], sCsrf: false)->status);
        self::assertSame(403, $this->post('migruj', ['csrf' => str_repeat('0', 64)], sCsrf: false)->status);
        self::assertFalse($this->tabulkaExistuje());
        self::assertSame(405, $this->get('migruj')->status);
    }

    public function testAktualizaciaSpustiMigracie(): void
    {
        $this->sMigraciou();
        $this->prihlas('sef@example.sk');
        self::assertSame(303, $this->post('migruj', [])->status);
        self::assertTrue($this->tabulkaExistuje());
        self::assertSame(['chybajuce' => [], 'zmenene' => []], $this->migracie->stav());
        $o = $this->get('prehlad');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('Databáza je aktualizovaná (spustené: ' . self::MIGRACIA_NAVYSE . ')', $o->telo);
    }

    public function testZmenenaMigraciaBezTlacidla(): void
    {
        $this->sMigraciou("-- zmenená\nCREATE TABLE x (id INT);\n");
        $this->prihlas('sef@example.sk');
        $o = $this->get('prehlad');
        self::assertSame(503, $o->status);
        self::assertStringContainsString('Už spustená migrácia sa zmenila: 0001_adm_pouzivatelia.sql', $o->telo);
        self::assertStringNotContainsString('Aktualizovať databázu</button>', $o->telo);
    }

    public function testChybovaStrankaPovieOChybajucejMigracii(): void
    {
        $this->sMigraciou();
        self::assertStringContainsString('chýba: ' . self::MIGRACIA_NAVYSE, Web::textChyby($this->db, $this->priecinokMigracii));
        self::assertStringContainsString('Administrácia má chybu', Web::textChyby($this->db));
        self::assertStringContainsString('Administrácia má chybu', Web::textChyby(null));
    }
}

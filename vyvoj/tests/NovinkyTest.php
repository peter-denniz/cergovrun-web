<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Aplikacia;
use Cergovrun\Admin\Blokovanie;
use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\NovinkyAkcie;
use Cergovrun\Admin\Odpoved;
use Cergovrun\Admin\Posta;
use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Admin\Poziadavka;
use Cergovrun\Admin\Prihlasenie;
use Cergovrun\Admin\Relacia;
use Cergovrun\Admin\Tokeny;
use Cergovrun\Generator\Subory;
use Cergovrun\Obsah\CistenieHtml;
use Cergovrun\Obsah\Clanok;
use Cergovrun\Obsah\Formatovac;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Novinky;
use Cergovrun\Obsah\Zverejnenie;
use RuntimeException;

/** Krok 5: Novinky cez Aplikacia (koncept, náhľad, zverejnenie do lokálneho cieľa), roly a CSRF nových akcií. */
final class NovinkyTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';

    private string $repo;
    private string $tmp;
    /** @var array<string, mixed> */
    private array $relaciaData = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-novinky-test-' . bin2hex(random_bytes(4));
        $p = new Pouzivatelia($this->db);
        $p->vytvor('redaktor@example.sk', 'Red', 'redaktor', Hesla::hash(self::HESLO));
        (new Import($this->db))->spusti($this->repo . '/data');
        $this->relaciaData = [];
    }

    protected function tearDown(): void
    {
        Subory::zmaz($this->tmp);
    }

    private function app(): Aplikacia
    {
        $posta = new class implements Posta {
            public function posli(string $komu, string $predmet, string $text): void
            {
            }
        };
        $relacia = new Relacia($this->relaciaData, static function (): void {
        }, $this->hodiny());
        $pouzivatelia = new Pouzivatelia($this->db);
        $novinky = new NovinkyAkcie(
            new Novinky($this->db, $this->hodiny()),
            new Zverejnenie($this->db, $this->repo, $this->tmp . '/web', $this->tmp . '/nahlad'),
            $this->repo,
            $relacia,
            '/admin/',
            self::URL,
        );
        return new Aplikacia($pouzivatelia, new Prihlasenie($pouzivatelia, new Blokovanie($this->db, $this->hodiny()),
            str_repeat('cd', 32), $this->hodiny()), new Tokeny($this->db, $this->hodiny()), $relacia, $posta, self::URL,
            $this->hodiny(), $novinky);
    }

    /** @param array<string, string> $get */
    private function get(string $akcia, array $get = []): Odpoved
    {
        return $this->app()->spracuj(new Poziadavka('GET', ['a' => $akcia] + $get, [], '10.0.0.1'));
    }

    /** @param array<string, string> $post */
    private function post(string $akcia, array $post = [], bool $sCsrf = true): Odpoved
    {
        if ($sCsrf) {
            $post['csrf'] = (string) ($this->relaciaData['csrf'] ?? '');
        }
        return $this->app()->spracuj(new Poziadavka('POST', ['a' => $akcia], $post, '10.0.0.1'));
    }

    private function prihlas(): void
    {
        $this->relaciaData = [];
        $this->get('prihlasenie');
        self::assertSame(303, $this->post('prihlasenie', ['email' => 'redaktor@example.sk', 'heslo' => self::HESLO])->status);
    }

    /** @return array<string, string> */
    private function clanok(array $zmena = []): array
    {
        return $zmena + [
            'id' => '', 'verzia' => '0', 'krok' => 'ulozit',
            'nazov' => 'Jarný výbeh na Lysú & späť', 'datum' => '2026-12-05', 'kategoria' => 'Klub',
            'perex' => 'Stretneme sa v sobotu ráno pri chate "Na Lysej".', 'obrazok' => 'galeria/cesta-jesen.jpg',
            'obrazok_popis' => 'Lesná cesta', 'obsah' => "<p>Beží sa <b>pomaly</b>.</p>\n<ul><li>10 km</li></ul>",
        ];
    }

    private function idZPresmerovania(Odpoved $o): int
    {
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame(1, preg_match('/[?&]id=(\d+)/', $o->hlavicky['Location'], $m), $o->hlavicky['Location']);
        return (int) $m[1];
    }

    private function webNovinky(): string
    {
        $subor = $this->tmp . '/web/cergovrun.sk/data/novinky.json';
        return is_file($subor) ? (string) file_get_contents($subor) : '';
    }

    /** @return array<string, mixed> */
    private function riadok(int $id): array
    {
        $q = $this->db->prepare('SELECT * FROM adm_obsah WHERE id = ?');
        $q->execute([$id]);
        return $q->fetch();
    }

    private function sprava(): string
    {
        return (string) ($this->relaciaData['sprava'] ?? '');
    }

    public function testRedaktorVytvoriClanokUloziKonceptZverejniHoAJeVoVygenerovanomWebe(): void
    {
        $this->prihlas();
        $o = $this->get('novinka');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('name="csrf"', $o->telo);
        self::assertStringContainsString('editor.js', $o->telo);

        $id = $this->idZPresmerovania($this->post('novinka_uloz', $this->clanok()));
        $r = $this->riadok($id);
        self::assertSame('koncept', $r['stav']);
        self::assertSame('jarny-vybeh-na-lysu-spat', $r['kluc']);
        self::assertSame('Koncept je uložený.', $this->sprava());

        // koncept sa pri zverejnení webu nedostane von
        self::assertSame(303, $this->post('zverejnit_web')->status);
        self::assertStringContainsString('hreben-2026', $this->webNovinky());
        self::assertStringNotContainsString('jarny-vybeh-na-lysu-spat', $this->webNovinky());

        $o = $this->post('novinka_uloz', $this->clanok(['id' => (string) $id, 'verzia' => (string) $r['verzia'], 'krok' => 'zverejnit']));
        self::assertSame($id, $this->idZPresmerovania($o));
        self::assertSame('Článok je zverejnený na webe.', $this->sprava());
        self::assertSame('zverejnene', $this->riadok($id)['stav']);
        $web = json_decode($this->webNovinky(), true);
        $clanok = array_values(array_filter($web, static fn (array $c): bool => $c['slug'] === 'jarny-vybeh-na-lysu-spat'));
        self::assertCount(1, $clanok);
        self::assertSame('Jarný výbeh na Lysú & späť', $clanok[0]['nazov']);
        self::assertSame("<p>Beží sa <b>pomaly</b>.</p>\n<ul><li>10 km</li></ul>", $clanok[0]['obsah']);
        self::assertSame(['slug', 'nazov', 'datum', 'kategoria', 'obrazok', 'obrazok_popis', 'perex', 'obsah', 'ukazka'], array_keys($clanok[0]));
        self::assertFileExists($this->tmp . '/web/cergovrun.sk/novinky/index.html');
        self::assertFileExists($this->tmp . '/web/behhrebenomcergova.cergovrun.sk/index.html');

        // zoznam ukazuje článok so stavom
        $o = $this->get('novinky', ['q' => 'lysú']);
        self::assertStringContainsString('Jarný výbeh na Lysú &amp; späť', $o->telo);
        self::assertStringContainsString('Zverejnené', $o->telo);
    }

    public function testUpravaZverejnenehoClankuNeuniknePredZverejnenim(): void
    {
        $this->prihlas();
        $id = (int) $this->db->query("SELECT id FROM adm_obsah WHERE kluc = 'hreben-2026'")->fetchColumn();
        $data = (new Novinky($this->db, $this->hodiny()))->najdi($id);
        $form = Clanok::doFormulara($data['data']);
        $form['nazov'] = 'Opravený nadpis';
        $o = $this->post('novinka_uloz', ['id' => (string) $id, 'verzia' => (string) $data['verzia'], 'krok' => 'ulozit'] + $form);
        $this->idZPresmerovania($o);
        self::assertStringContainsString('Na webe sa prejavia po zverejnení', $this->sprava());
        $r = $this->riadok($id);
        self::assertSame('zverejnene', $r['stav']);
        self::assertNotNull($r['koncept']);

        $this->post('zverejnit_web');
        self::assertStringNotContainsString('Opravený nadpis', $this->webNovinky());
        self::assertStringContainsString('neuverejnené zmeny', $this->get('novinky')->telo);

        // druhé uloženie so starou verziou = súbežná úprava
        $o = $this->post('novinka_uloz', ['id' => (string) $id, 'verzia' => (string) $data['verzia'], 'krok' => 'ulozit'] + $form);
        self::assertSame(409, $o->status);
        self::assertStringContainsString('niekto iný', $o->telo);

        $o = $this->post('novinka_uloz', ['id' => (string) $id, 'verzia' => (string) $r['verzia'], 'krok' => 'zverejnit'] + $form);
        $this->idZPresmerovania($o);
        self::assertStringContainsString('Opravený nadpis', $this->webNovinky());
        self::assertNull($this->riadok($id)['koncept']);

        // stiahnutie z webu
        $this->post('novinka_stiahnut', ['id' => (string) $id]);
        self::assertSame('koncept', $this->riadok($id)['stav']);
        self::assertStringNotContainsString('hreben-2026', $this->webNovinky());
        // zmazať sa dá len koncept
        $this->post('novinka_zmazat', ['id' => (string) $id]);
        self::assertFalse($this->db->query("SELECT id FROM adm_obsah WHERE id = {$id}")->fetch());
    }

    public function testNahladUkazeKonceptLenTejtoRelaciiANicNezverejni(): void
    {
        $this->prihlas();
        $o = $this->post('novinka_uloz', $this->clanok(['krok' => 'nahlad']));
        $id = $this->idZPresmerovania($o);
        self::assertSame(1, preg_match('/nahlad=([0-9a-f]{32})/', $o->hlavicky['Location'], $m));
        $pid = $m[1];
        $editor = $this->get('novinka', ['id' => (string) $id, 'nahlad' => $pid]);
        self::assertStringContainsString(self::URL . 'index.php/nahlad/' . $pid . '/cergovrun.sk/novinky/#jarny-vybeh-na-lysu-spat', $editor->telo);

        $subor = $this->get('nahlad_subor', ['p' => $pid . '/cergovrun.sk/data/novinky.json']);
        self::assertSame(200, $subor->status);
        self::assertStringContainsString('jarny-vybeh-na-lysu-spat', $subor->telo);
        self::assertStringStartsWith('application/json', $subor->hlavicky['Content-Type']);
        $html = $this->get('nahlad_subor', ['p' => $pid . '/cergovrun.sk/novinky/']);
        self::assertSame(200, $html->status);
        self::assertStringContainsString("script-src 'self'", $html->hlavicky['Content-Security-Policy']);
        // odkazy medzi webmi ukazujú do náhľadu, nie na ostrý web
        self::assertStringContainsString(self::URL . 'index.php/nahlad/' . $pid . '/behhrebenomcergova.cergovrun.sk/', $html->telo);
        self::assertSame(303, $this->get('nahlad_subor', ['p' => $pid . '/cergovrun.sk/novinky'])->status);
        foreach (['/../web/x', '/cergovrun.sk/.htaccess', '/cergovrun.sk/..\\..\\x', '/neexistuje.html', '/cergovrun.sk/data/README.md'] as $zla) {
            self::assertSame(404, $this->get('nahlad_subor', ['p' => $pid . $zla])->status, $zla);
        }
        self::assertSame('', $this->webNovinky(), 'náhľad nič nezverejnil');
        self::assertSame('koncept', $this->riadok($id)['stav']);

        // iná relácia (iný používateľ alebo po odhlásení) náhľad neotvorí
        $this->prihlas();
        self::assertSame(404, $this->get('nahlad_subor', ['p' => $pid . '/cergovrun.sk/data/novinky.json'])->status);
    }

    public function testNoveAkcieVyzadujuPrihlasenieCsrfAMetodu(): void
    {
        $posty = ['novinka_uloz', 'novinka_stiahnut', 'novinka_zahodit', 'novinka_zmazat', 'zverejnit_web'];
        foreach (['novinky', 'novinka', 'nahlad_subor'] as $a) {
            $o = $this->get($a);
            self::assertSame(303, $o->status, $a);
            self::assertSame('/admin/?a=prihlasenie', $o->hlavicky['Location'], $a);
        }
        $this->get('prihlasenie'); // CSRF token pre anonyma
        foreach ($posty as $a) {
            self::assertSame('/admin/?a=prihlasenie', $this->post($a, $this->clanok())->hlavicky['Location'] ?? '', $a);
        }
        $this->prihlas();
        $pred = (int) $this->db->query('SELECT COUNT(*) FROM adm_obsah')->fetchColumn();
        foreach ($posty as $a) {
            self::assertSame(403, $this->post($a, $this->clanok(), sCsrf: false)->status, $a);
            self::assertSame(405, $this->get($a)->status, $a);
        }
        self::assertSame($pred, (int) $this->db->query('SELECT COUNT(*) FROM adm_obsah')->fetchColumn());
        self::assertDirectoryDoesNotExist($this->tmp . '/web/cergovrun.sk');
        // Novinky sú v menu redaktora, Používatelia nie
        $prehlad = $this->get('prehlad')->telo;
        self::assertStringContainsString('?a=novinky', $prehlad);
        self::assertStringNotContainsString('?a=pouzivatelia', $prehlad);
    }

    public function testNebezpecnyVstupSaOdmietneAleboVycisti(): void
    {
        $this->prihlas();
        $pred = (int) $this->db->query('SELECT COUNT(*) FROM adm_obsah')->fetchColumn();
        foreach (['nazov', 'perex', 'kategoria', 'obrazok_popis'] as $pole) {
            $o = $this->post('novinka_uloz', $this->clanok([$pole => 'x<img src=x onerror=alert(1)>']));
            self::assertSame(422, $o->status, $pole);
            self::assertStringNotContainsString('<img src=x', $o->telo, $pole); // formulár hodnotu escapuje
            self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $o->telo, $pole);
        }
        self::assertSame(422, $this->post('novinka_uloz', $this->clanok(['obrazok_popis' => 'x" onerror="alert(1)']))->status);
        self::assertSame(422, $this->post('novinka_uloz', $this->clanok(['nazov' => 'a &lt;b']))->status);
        self::assertSame(422, $this->post('novinka_uloz', $this->clanok(['obrazok' => '../config/config.php']))->status);
        self::assertSame(422, $this->post('novinka_uloz', $this->clanok(['slug' => 'Zlá adresa']))->status);
        self::assertSame(422, $this->post('novinka_uloz', $this->clanok(['datum' => '2026-02-30']))->status);
        self::assertSame($pred, (int) $this->db->query('SELECT COUNT(*) FROM adm_obsah')->fetchColumn());
        // rovnaká adresa ako existujúci článok
        self::assertSame(409, $this->post('novinka_uloz', $this->clanok(['slug' => 'hreben-2026']))->status);

        $id = $this->idZPresmerovania($this->post('novinka_uloz', $this->clanok([
            'obsah' => '<p onclick="x()">A<script>alert(1)</script></p><a href="javascript:alert(1)">b</a>'
                . '<a href="https://zasrun.sk/?a=1&amp;b=2" target="_blank">c</a><div>d</div><img src=x onerror=y><span style="color:red">e</span><!-- k -->',
        ])));
        $data = json_decode($this->riadok($id)['data'], true);
        self::assertSame('<p>A</p>b<a href="https://zasrun.sk/?a=1&amp;b=2">c</a><p>d</p>e', $data['obsah']);
    }

    public function testImportovaneClankyPrejduFormularomBezZmeny(): void
    {
        $obrazky = (new NovinkyAkcie(new Novinky($this->db, $this->hodiny()),
            new Zverejnenie($this->db, $this->repo, $this->tmp . '/web', $this->tmp . '/nahlad'), $this->repo,
            new Relacia($this->relaciaData, static function (): void {
            }, $this->hodiny()), '/admin/', self::URL))->obrazky();
        $riadky = $this->db->query("SELECT data FROM adm_obsah WHERE typ = 'novinka'")->fetchAll();
        self::assertNotEmpty($riadky);
        foreach ($riadky as $r) {
            $povodne = json_decode($r['data'], true);
            [$data, $chyby] = Clanok::zFormulara(Clanok::doFormulara($povodne), $povodne, $obrazky);
            self::assertSame([], $chyby, $povodne['slug']);
            self::assertSame($r['data'], Formatovac::kompaktne($data), $povodne['slug']);
            self::assertSame($povodne['obsah'], CistenieHtml::cisti($povodne['obsah']));
        }
    }

    public function testZlyhaneZverejnenieNechaClanokAkoKonceptAWebNezmeni(): void
    {
        $this->prihlas();
        $this->post('zverejnit_web');
        $pred = $this->webNovinky();
        self::assertNotSame('', $pred);
        $this->db->exec("DELETE FROM adm_obsah WHERE typ = 'klub'"); // export by nevytvoril klub.json
        $id = $this->idZPresmerovania($this->post('novinka_uloz', $this->clanok(['krok' => 'zverejnit'])));
        self::assertStringStartsWith('!Článok je uložený, ale zverejnenie zlyhalo', $this->sprava());
        self::assertSame('koncept', $this->riadok($id)['stav']);
        self::assertSame($pred, $this->webNovinky());
    }

    public function testCielZverejneniaNesmieBytVRepe(): void
    {
        foreach ([$this->repo, $this->repo . '/data', $this->repo . '/dist', ''] as $zly) {
            try {
                Zverejnenie::overCiel($this->repo, $zly);
                self::fail("prešiel cieľ '{$zly}'");
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
        Zverejnenie::overCiel($this->repo, $this->repo . '/dist/zverejnene');
        Zverejnenie::overCiel($this->repo, sys_get_temp_dir() . '/niekde');
        $this->expectException(RuntimeException::class);
        new Zverejnenie($this->db, $this->repo, $this->tmp . '/a', $this->tmp . '/a');
    }

    public function testSlugZNadpisu(): void
    {
        self::assertSame('beh-hrebenom-cergova-2026-novy-tratovy-rekord', Clanok::slug('Beh hrebeňom Čergova 2026: nový traťový rekord'));
        self::assertSame('', Clanok::slug('!!!'));
        self::assertTrue(Clanok::jePlatnySlug('umirak-2026'));
        self::assertFalse(Clanok::jePlatnySlug('-x'));
        self::assertFalse(Clanok::jePlatnySlug('Ab'));
    }

    public function testEditorMaPravuListuSTlacidlamiMimoFormulara(): void
    {
        $this->prihlas();
        $o = $this->get('novinka');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('<aside class="lista" aria-label="Akcie: Nový článok" data-sleduj="f-editor">', $o->telo);
        self::assertStringContainsString('<form class="editor" id="f-editor" method="post"', $o->telo);
        foreach (['ulozit' => 'Uložiť koncept', 'nahlad' => 'Náhľad', 'zverejnit' => 'Zverejniť'] as $krok => $text) {
            self::assertMatchesRegularExpression('~<button type="submit" form="f-editor" name="krok" value="' . $krok . '"[^>]*>' . $text . '</button>~u', $o->telo);
        }
        // tlačidlá kroku sú len v lište (za formulárom), nie vo formulári
        $form = substr($o->telo, (int) strpos($o->telo, 'id="f-editor"'), (int) strpos($o->telo, '</form>', (int) strpos($o->telo, 'id="f-editor"')) - (int) strpos($o->telo, 'id="f-editor"'));
        self::assertStringNotContainsString('name="krok"', $form);
        self::assertStringContainsString('lista.css', $o->telo);
        self::assertStringContainsString('lista.js', $o->telo);
        self::assertStringContainsString("style-src 'self' 'unsafe-inline'", $o->hlavicky['Content-Security-Policy']);
    }

    public function testListaNeulozeneZmenyAOdkazy(): void
    {
        $l = (new \Cergovrun\Admin\Lista('X <b>', ['f-a']))->kroky('f-a', 'Uložiť', false)->neulozene()
            ->odkaz('Náhľad', 'http://x/?a=1&b=2', true)->dalsie('<form id="z"></form>')->upravene('2026-11-28 10:05:00', 'Jana');
        $h = $l->html();
        self::assertStringContainsString('aria-label="Akcie: X &lt;b&gt;"', $h);
        self::assertStringContainsString('data-neulozene="1"', $h);
        self::assertStringContainsString('<p class="lista-neulozene" role="status">Neuložené zmeny</p>', $h);
        self::assertStringNotContainsString('value="zverejnit"', $h);
        self::assertStringContainsString('href="http://x/?a=1&amp;b=2" target="_blank" rel="noopener"', $h);
        self::assertStringContainsString('Posledná úprava: 28. 11. 2026 10:05 UTC · Jana', $h);
        self::assertStringStartsWith('<div class="s-listou"><div class="s-listou-obsah">obsah</div><aside class="lista"', (new \Cergovrun\Admin\Lista('Y'))->obal('obsah'));
    }
}

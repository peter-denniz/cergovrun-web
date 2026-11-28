<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Migracie;
use Closure;
use DateTimeImmutable;
use DomainException;
use Throwable;

/**
 * Smerovanie a akcie administrácie (krok 2: prihlásenie, obnova hesla, pozvánky, používatelia; krok 5: Novinky v NovinkyAkcie).
 * Každá akcia má v AKCIE povolené metódy a oprávnenie (Roly::OPRAVNENIA); null = verejná.
 * Každý POST musí mať platný CSRF token. Používateľ sa pri každej požiadavke načíta z DB.
 */
final class Aplikacia
{
    /** akcia => [povolené metódy, oprávnenie alebo null] */
    public const AKCIE = [
        'prehlad' => [['GET'], 'prehlad'],
        'prihlasenie' => [['GET', 'POST'], null],
        'odhlasenie' => [['POST'], null],
        'zabudnute' => [['GET', 'POST'], null],
        'obnova' => [['GET', 'POST'], null],
        'pozvanka' => [['GET', 'POST'], null],
        'pouzivatelia' => [['GET'], 'pouzivatelia'],
        'pozvat' => [['POST'], 'pouzivatelia'],
        'rola' => [['POST'], 'pouzivatelia'],
        'blokovat' => [['POST'], 'pouzivatelia'],
        'migruj' => [['POST'], 'migracie'],
    ];

    /** Nový odkaz na obnovu hesla najskôr po 5 minútach (ochrana pred zahltením schránky). */
    public const ZNOVA_OBNOVA_S = 300;

    private const NEPLATNY_ODKAZ = 'Odkaz je neplatný, už bol použitý alebo vypršal (platí 1 hodinu).';

    private string $cesta;

    /**
     * @param string $adminUrl absolútna adresa administrácie pre odkazy v e-mailoch, napr. https://cergovrun.sk/admin/
     * @param Closure(): DateTimeImmutable $teraz
     */
    public function __construct(
        private Pouzivatelia $pouzivatelia,
        private Prihlasenie $prihlasenie,
        private Tokeny $tokeny,
        private Relacia $relacia,
        private Posta $posta,
        private string $adminUrl,
        private Closure $teraz,
        private ?NovinkyAkcie $novinky = null,
        private ?MediaAkcie $media = null,
        private ?PretekyAkcie $preteky = null,
        private ?HistoriaAkcie $historia = null,
        private ?VzhladAkcie $vzhlad = null,
        private ?VyzvyAkcie $vyzvy = null,
        private ?StrankyAkcie $stranky = null,
        private ?Migracie $migracie = null,
    ) {
        $this->cesta = self::cestaZUrl($adminUrl);
    }

    public static function cestaZUrl(string $adminUrl): string
    {
        $cesta = (string) (parse_url($adminUrl, PHP_URL_PATH) ?: '/');
        return str_ends_with($cesta, '/') ? $cesta : $cesta . '/';
    }

    public function spracuj(Poziadavka $p): Odpoved
    {
        $akcia = $p->akcia() === '' ? 'prehlad' : $p->akcia();
        $definicia = self::AKCIE[$akcia] ?? ($this->novinky !== null ? (NovinkyAkcie::AKCIE[$akcia] ?? null) : null)
            ?? ($this->media !== null ? (MediaAkcie::AKCIE[$akcia] ?? null) : null)
            ?? ($this->preteky !== null ? (PretekyAkcie::AKCIE[$akcia] ?? null) : null)
            ?? ($this->historia !== null ? (HistoriaAkcie::AKCIE[$akcia] ?? null) : null)
            ?? ($this->vzhlad !== null ? (VzhladAkcie::AKCIE[$akcia] ?? null) : null)
            ?? ($this->vyzvy !== null ? (VyzvyAkcie::AKCIE[$akcia] ?? null) : null)
            ?? ($this->stranky !== null ? (StrankyAkcie::AKCIE[$akcia] ?? null) : null);
        if ($definicia === null) {
            return $this->stranka('Stránka neexistuje', '<p><a href="' . Sablony::e($this->cesta) . '">Späť</a></p>', null, 404);
        }
        [$metody, $opravnenie] = $definicia;
        if (!in_array($p->metoda, $metody, true)) {
            $o = $this->stranka('Nepovolená metóda', '', null, 405);
            $o->hlavicky['Allow'] = implode(', ', $metody);
            return $o;
        }
        if ($p->metoda === 'POST' && !$this->relacia->overCsrf($p->post['csrf'] ?? null)) {
            return $this->stranka('Formulár vypršal', '<p>Platnosť formulára vypršala. <a href="' . Sablony::e($this->cesta)
                . '?a=' . Sablony::e($akcia === 'odhlasenie' ? 'prihlasenie' : $akcia) . '">Skúste to znova.</a></p>', null, 403);
        }

        $ja = $this->aktualny();
        if ($opravnenie !== null) {
            if ($ja === null) {
                return $this->presmeruj('prihlasenie');
            }
            if (!Roly::smie((string) $ja['rola'], $opravnenie)) {
                return $this->stranka('Prístup zamietnutý', '<p>Na túto časť nemáte oprávnenie.</p>', $ja, 403);
            }
            // Nespustené migrácie: namiesto chyby PDO jasná hláška (verejné akcie – prihlásenie, obnova hesla – idú ďalej).
            if ($this->migracie !== null) {
                if ($akcia === 'migruj') {
                    return $this->migruj($ja);
                }
                $stav = $this->migracie->stav();
                if ($stav['chybajuce'] !== [] || $stav['zmenene'] !== []) {
                    return $this->staraDatabaza($stav, $ja);
                }
            }
        }

        if (isset(NovinkyAkcie::AKCIE[$akcia]) && $this->novinky !== null && $ja !== null) {
            return $this->novinky->spracuj($akcia, $p, $ja);
        }
        if (isset(MediaAkcie::AKCIE[$akcia]) && $this->media !== null && $ja !== null) {
            return $this->media->spracuj($akcia, $p, $ja);
        }
        if (isset(PretekyAkcie::AKCIE[$akcia]) && $this->preteky !== null && $ja !== null) {
            return $this->preteky->spracuj($akcia, $p, $ja);
        }
        if (isset(HistoriaAkcie::AKCIE[$akcia]) && $this->historia !== null && $ja !== null) {
            return $this->historia->spracuj($akcia, $p, $ja);
        }
        if (isset(VzhladAkcie::AKCIE[$akcia]) && $this->vzhlad !== null && $ja !== null) {
            return $this->vzhlad->spracuj($akcia, $p, $ja);
        }
        if (isset(VyzvyAkcie::AKCIE[$akcia]) && $this->vyzvy !== null && $ja !== null) {
            return $this->vyzvy->spracuj($akcia, $p, $ja);
        }
        if (isset(StrankyAkcie::AKCIE[$akcia]) && $this->stranky !== null && $ja !== null) {
            return $this->stranky->spracuj($akcia, $p, $ja);
        }

        return match ($akcia) {
            'prehlad' => $this->prehlad($ja),
            'prihlasenie' => $this->prihlasenie($p, $ja),
            'odhlasenie' => $this->odhlasenie(),
            'zabudnute' => $this->zabudnute($p),
            'obnova' => $this->noveHeslo($p, 'obnova'),
            'pozvanka' => $this->noveHeslo($p, 'pozvanka'),
            'pouzivatelia' => $this->zoznamPouzivatelov($ja),
            'pozvat' => $this->pozvat($p, $ja),
            'rola' => $this->zmenRolu($p, $ja),
            'blokovat' => $this->blokovat($p, $ja),
            'migruj' => $this->presmeruj('prehlad'),
        };
    }

    /**
     * Stránka „Databáza potrebuje aktualizáciu“ (503). Hlavný admin vidí zoznam a tlačidlo, ostatní len výzvu kontaktovať správcu.
     * @param array{chybajuce: list<string>, zmenene: list<string>} $stav
     * @param array<string, mixed> $ja
     */
    private function staraDatabaza(array $stav, array $ja): Odpoved
    {
        $obsah = Sablony::flash($this->relacia->vezmiSpravu());
        if (!Roly::smie((string) $ja['rola'], 'migracie')) {
            $obsah .= Sablony::sprava('Databáza potrebuje aktualizáciu. Kontaktujte správcu (hlavného admina), administrácia zatiaľ nefunguje.', true);
            return $this->stranka('Databáza potrebuje aktualizáciu', $obsah, $ja, 503);
        }
        if ($stav['chybajuce'] !== []) {
            $obsah .= Sablony::sprava('Databáza potrebuje aktualizáciu (chýba: ' . implode(', ', $stav['chybajuce']) . ').', true);
        }
        if ($stav['zmenene'] !== []) {
            $obsah .= Sablony::sprava('Už spustená migrácia sa zmenila: ' . implode(', ', $stav['zmenene'])
                . '. Aktualizácia to neopraví – zmena patrí do novej migrácie, kontaktujte vývojára.', true);
        } else {
            $obsah .= '<p>Spustite <code>php app/migruj.php</code> (príkazový riadok) alebo kliknite na tlačidlo (napr. na Websupporte bez príkazového riadku). '
                . 'Pred aktualizáciou odporúčame zálohu databázy.</p>'
                . '<form method="post" action="' . Sablony::e($this->cesta) . '?a=migruj">' . Sablony::csrf($this->relacia->csrfToken())
                . '<button class="hlavne" type="submit">Aktualizovať databázu</button></form>';
        }
        return $this->stranka('Databáza potrebuje aktualizáciu', $obsah, $ja, 503);
    }

    /**
     * Tlačidlo „Aktualizovať databázu“: rovnaká logika ako app/migruj.php. Do Histórie sa nezapisuje (tá eviduje obsah
     * s tlačidlom Vrátiť, migrácia sa vrátiť nedá); záznam ostáva v adm_migracie a v logu servera.
     * @param array<string, mixed> $ja
     */
    private function migruj(array $ja): Odpoved
    {
        try {
            $nove = $this->migracie?->spusti() ?? [];
            error_log('Administrácia Čergovrun: migrácie spustil používateľ ' . (int) $ja['id'] . ': ' . ($nove === [] ? 'žiadne' : implode(', ', $nove)));
            $this->relacia->nastavSpravu($nove === [] ? 'Databáza je už aktuálna.' : 'Databáza je aktualizovaná (spustené: ' . implode(', ', $nove) . ').');
        } catch (Throwable $e) {
            error_log('Administrácia Čergovrun: migrácie zlyhali: ' . $e->getMessage());
            $this->relacia->nastavSpravu('!Aktualizácia databázy zlyhala: ' . $e->getMessage());
        }
        return $this->presmeruj('prehlad');
    }

    /**
     * Prihlásený používateľ z DB. Zmazaný, zablokovaný, bez hesla alebo so zmenenou verziou relácie = odhlásenie.
     * @return array<string, mixed>|null
     */
    private function aktualny(): ?array
    {
        $s = $this->relacia->prihlaseny();
        if ($s === null) {
            return null;
        }
        $p = $this->pouzivatelia->najdi($s['id']);
        if ($p === null || (int) $p['zablokovany'] === 1 || $p['heslo_hash'] === null
            || (int) $p['relacia_verzia'] !== $s['verzia']) {
            $this->relacia->odhlas();
            $this->relacia->nastavSpravu('Boli ste odhlásený. Prihláste sa znova.');
            return null;
        }
        return $p;
    }

    /** @param array<string, mixed>|null $ja */
    private function prehlad(?array $ja): Odpoved
    {
        $obsah = Sablony::flash($this->relacia->vezmiSpravu()) . '<div class="karty">';
        if ($this->novinky !== null && $ja !== null && Roly::smie((string) $ja['rola'], 'novinky')) {
            $n = $this->novinky->pocty();
            $obsah .= '<div class="karta"><h2>Novinky</h2><p>' . $n['zverejnene'] . ' zverejnených, ' . $n['koncept'] . ' konceptov'
                . ($n['zmeny'] > 0 ? ', ' . $n['zmeny'] . ' s neuverejnenými zmenami' : '') . '.</p><p><a class="tlacidlo hlavne" href="'
                . Sablony::e($this->cesta) . '?a=novinka">+ Nový článok</a> <a class="tlacidlo" href="' . Sablony::e($this->cesta)
                . '?a=novinky">Všetky články</a></p></div>';
        }
        if ($ja !== null && Roly::smie((string) $ja['rola'], 'pouzivatelia')) {
            $obsah .= '<div class="karta"><h2>Používatelia</h2><p>Pozvánky, roly a blokovanie účtov.</p><p><a class="tlacidlo" href="'
                . Sablony::e($this->cesta) . '?a=pouzivatelia">Spravovať</a></p></div>';
        }
        if ($this->media !== null && $ja !== null && Roly::smie((string) $ja['rola'], 'fotky')) {
            $obsah .= '<div class="karta"><h2>Fotky a galéria</h2><p>Nahratie fotiek (zmenšia sa, bez EXIF), galéria na úvode webu.</p><p><a class="tlacidlo hlavne" href="'
                . Sablony::e($this->cesta) . '?a=fotky">Fotky</a> <a class="tlacidlo" href="' . Sablony::e($this->cesta) . '?a=galeria">Galéria</a></p></div>';
        }
        if ($this->media !== null && $ja !== null && Roly::smie((string) $ja['rola'], 'subory')) {
            $obsah .= '<div class="karta"><h2>Súbory na stiahnutie</h2><p>PDF a GPX (propozície, trate).</p><p><a class="tlacidlo" href="'
                . Sablony::e($this->cesta) . '?a=subory">Súbory</a></p></div>';
        }
        if ($this->stranky !== null && $ja !== null && Roly::smie((string) $ja['rola'], 'texty_stranok')) {
            $n = $this->stranky->pocty();
            $obsah .= '<div class="karta"><h2>Stránky</h2><p>Texty, nadpisy, obrázky a odkazy stránok troch webov (úvod, O klube, 404, titulky stránok)'
                . ($n['zmeny'] > 0 ? ' (' . $n['zmeny'] . ' s neuverejnenými zmenami)' : '') . '.</p><p><a class="tlacidlo" href="'
                . Sablony::e($this->cesta) . '?a=stranky">Stránky</a></p></div>';
        }
        if ($this->preteky !== null && $ja !== null && Roly::smie((string) $ja['rola'], 'preteky')) {
            $n = $this->preteky->pocty();
            $obsah .= '<div class="karta"><h2>Preteky</h2><p>Texty, termíny, propozície, výsledky a anglická verzia Behu hrebeňom'
                . ($n['zmeny'] > 0 ? ' (' . $n['zmeny'] . ' s neuverejnenými zmenami)' : '') . '.</p><p><a class="tlacidlo" href="'
                . Sablony::e($this->cesta) . '?a=preteky">Preteky</a></p></div>';
        }
        if ($this->historia !== null && $ja !== null && Roly::smie((string) $ja['rola'], 'historia')) {
            $obsah .= '<div class="karta"><h2>História a zálohy</h2><p>Kto čo kedy zmenil, tlačidlo Vrátiť; zálohy databázy a médií.</p><p><a class="tlacidlo" href="'
                . Sablony::e($this->cesta) . '?a=historia">História</a> <a class="tlacidlo" href="' . Sablony::e($this->cesta) . '?a=zalohy">Zálohy</a></p></div>';
        }
        if ($this->vzhlad !== null && $ja !== null && Roly::smie((string) $ja['rola'], 'vzhlad')) {
            $obsah .= '<div class="karta"><h2>Vzhľad webu</h2><p>Menu každého webu (poradie, názvy SK a EN) a spoločná pätička.</p><p><a class="tlacidlo" href="'
                . Sablony::e($this->cesta) . '?a=vzhlad">Vzhľad webu</a></p></div>';
        }
        if ($this->vyzvy !== null && $ja !== null && Roly::smie((string) $ja['rola'], 'vyzvy_rebricek')) {
            $obsah .= '<div class="karta"><h2>Výzvy</h2><p>Rebríček Behaj Čergov (skryť, zmazať záznam) a názov a text výzvy na webe.</p><p><a class="tlacidlo" href="'
                . Sablony::e($this->cesta) . '?a=vyzvy">Výzvy</a></p></div>';
        }
        $obsah .= '</div><p class="male">Ďalšie časti administrácie pribudnú v ďalších krokoch.</p>';
        return $this->stranka('Prehľad', $obsah, $ja);
    }

    /** @param array<string, mixed>|null $ja */
    private function prihlasenie(Poziadavka $p, ?array $ja): Odpoved
    {
        if ($ja !== null) {
            return $this->presmeruj('prehlad');
        }
        if ($p->metoda === 'GET') {
            return $this->formPrihlasenia(Sablony::sprava($this->relacia->vezmiSpravu()));
        }
        $email = $p->post('email');
        $v = $this->prihlasenie->prihlas($email, $p->post('heslo'), $p->ip);
        return match ($v->stav) {
            StavPrihlasenia::Ok => $this->poPrihlaseni($v->pouzivatel ?? []),
            StavPrihlasenia::Zle => $this->formPrihlasenia(Sablony::sprava('Nesprávny e-mail alebo heslo.', true), $email, 200),
            StavPrihlasenia::Blokovane => $this->formPrihlasenia(Sablony::sprava(
                'Príliš veľa neúspešných pokusov. Prihlásenie je zablokované na 15 minút.',
                true
            ), $email, 429),
            StavPrihlasenia::ZablokovanyUcet => $this->formPrihlasenia(Sablony::sprava(
                'Účet je zablokovaný. Obráťte sa na hlavného admina.',
                true
            ), $email, 403),
        };
    }

    /** @param array<string, mixed> $pouzivatel */
    private function poPrihlaseni(array $pouzivatel): Odpoved
    {
        $this->relacia->prihlas($pouzivatel);
        return $this->presmeruj('prehlad');
    }

    private function formPrihlasenia(string $sprava, string $email = '', int $status = 200): Odpoved
    {
        return $this->stranka('Prihlásenie', $sprava . Sablony::formPrihlasenie($this->cesta, $this->relacia->csrfToken(), $email), null, $status);
    }

    private function odhlasenie(): Odpoved
    {
        $this->relacia->odhlas();
        $this->relacia->nastavSpravu('Boli ste odhlásený.');
        return $this->presmeruj('prihlasenie');
    }

    private function zabudnute(Poziadavka $p): Odpoved
    {
        if ($p->metoda === 'GET') {
            return $this->stranka('Zabudnuté heslo', Sablony::formZabudnute($this->cesta, $this->relacia->csrfToken()));
        }
        $this->posliObnovu($p->post('email'));
        // Rovnaká odpoveď bez ohľadu na to, či e-mail existuje.
        return $this->stranka('Zabudnuté heslo', Sablony::sprava(
            'Ak je e-mail zaregistrovaný, poslali sme naň odkaz na nastavenie nového hesla. Odkaz platí 1 hodinu.'
        ) . '<p><a href="' . Sablony::e($this->cesta) . '?a=prihlasenie">Späť na prihlásenie</a></p>');
    }

    private function posliObnovu(string $email): void
    {
        $u = $email === '' ? null : $this->pouzivatelia->najdiPodlaEmailu($email);
        if ($u === null || (int) $u['zablokovany'] === 1 || $u['heslo_hash'] === null) {
            return;
        }
        $posledny = $this->tokeny->poslednyVydany((int) $u['id'], 'obnova');
        if ($posledny !== null && ($this->teraz)()->getTimestamp() - $posledny->getTimestamp() < self::ZNOVA_OBNOVA_S) {
            return;
        }
        $token = $this->tokeny->vydaj((int) $u['id'], 'obnova');
        $this->posta->posli((string) $u['email'], 'Čergovrun: nové heslo do administrácie',
            "Dobrý deň,\n\nniekto (pravdepodobne vy) požiadal o nové heslo do administrácie webu Čergovrun.\n"
            . "Nové heslo si nastavíte na tomto odkaze (platí 1 hodinu, použiť sa dá raz):\n"
            . $this->odkaz('obnova', $token) . "\n\nAk ste o nové heslo nežiadali, e-mail ignorujte, heslo ostáva bez zmeny.\n");
    }

    /** Spoločný formulár pre obnovu hesla aj prijatie pozvánky. */
    private function noveHeslo(Poziadavka $p, string $typ): Odpoved
    {
        $titul = $typ === 'pozvanka' ? 'Prijatie pozvánky' : 'Nové heslo';
        $token = $p->metoda === 'GET' ? $p->get('t') : $p->post('t');
        $id = $this->tokeny->over($token, $typ);
        $u = $id === null ? null : $this->pouzivatelia->najdi($id);
        if ($u === null || (int) $u['zablokovany'] === 1) {
            return $this->stranka($titul, Sablony::sprava(self::NEPLATNY_ODKAZ, true) . '<p><a href="'
                . Sablony::e($this->cesta) . '?a=' . ($typ === 'pozvanka' ? 'prihlasenie' : 'zabudnute') . '">Pokračovať</a></p>', null, 410);
        }
        $form = fn (string $sprava = ''): Odpoved => $this->stranka($titul, $sprava
            . Sablony::formNoveHeslo($this->cesta, $this->relacia->csrfToken(), $typ, $token, (string) $u['email']));
        if ($p->metoda === 'GET') {
            return $form();
        }
        $chyba = Hesla::chyba($p->post('heslo'), $p->post('heslo2'));
        if ($chyba !== null) {
            return $form(Sablony::sprava($chyba, true));
        }
        if ($this->tokeny->pouzi($token, $typ) !== $id) {
            return $this->stranka($titul, Sablony::sprava(self::NEPLATNY_ODKAZ, true), null, 410);
        }
        $this->pouzivatelia->nastavHeslo($id, Hesla::hash($p->post('heslo')));
        $this->tokeny->zrus($id);
        $this->prihlasenie->odblokujEmail((string) $u['email']);
        $this->relacia->odhlas();
        $this->relacia->nastavSpravu('Heslo je nastavené. Prihláste sa.');
        return $this->presmeruj('prihlasenie');
    }

    /** @param array<string, mixed> $ja */
    private function zoznamPouzivatelov(array $ja): Odpoved
    {
        $sprava = $this->relacia->vezmiSpravu();
        $chyba = $sprava !== null && str_starts_with($sprava, '!');
        $obsah = Sablony::sprava($chyba ? substr($sprava, 1) : $sprava, $chyba)
            . Sablony::pouzivatelia($this->cesta, $this->relacia->csrfToken(), $this->pouzivatelia->zoznam(), $ja);
        return $this->stranka('Používatelia', $obsah, $ja);
    }

    /** @param array<string, mixed> $ja */
    private function pozvat(Poziadavka $p, array $ja): Odpoved
    {
        $rola = $p->post('rola');
        try {
            $u = $this->pouzivatelia->najdiPodlaEmailu($p->post('email'));
            if ($u !== null && $u['heslo_hash'] !== null) {
                throw new DomainException('Používateľ s týmto e-mailom už existuje.');
            }
            if ($u === null) {
                $id = $this->pouzivatelia->vytvor($p->post('email'), $p->post('meno'), $rola);
                $u = $this->pouzivatelia->najdi($id);
            }
            $token = $this->tokeny->vydaj((int) $u['id'], 'pozvanka');
            $kto = (string) ($ja['meno'] !== '' ? $ja['meno'] : $ja['email']);
            $this->posta->posli((string) $u['email'], 'Čergovrun: pozvánka do administrácie webu',
                "Dobrý deň,\n\n{$kto} vás pozval do administrácie webu Čergovrun (rola: "
                . (Roly::NAZOV[$u['rola']] ?? $u['rola']) . ").\n"
                . "Heslo si nastavíte na tomto odkaze (platí 1 hodinu, použiť sa dá raz):\n"
                . $this->odkaz('pozvanka', $token) . "\n\nAk odkaz vyprší, požiadajte o novú pozvánku.\n");
            $this->relacia->nastavSpravu('Pozvánka odoslaná na ' . $u['email'] . '.');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        }
        return $this->presmeruj('pouzivatelia');
    }

    /** @param array<string, mixed> $ja */
    private function zmenRolu(Poziadavka $p, array $ja): Odpoved
    {
        try {
            $ciel = $this->cielovy($p, $ja);
            $rola = $p->post('rola');
            if (!Roly::jePlatna($rola)) {
                throw new DomainException('Neplatná rola.');
            }
            if ($ciel['rola'] === 'hlavny_admin' && $rola !== 'hlavny_admin') {
                $this->overNiePoslednyHlavny($ciel);
            }
            $this->pouzivatelia->zmenRolu((int) $ciel['id'], $rola);
            $this->relacia->nastavSpravu('Rola používateľa ' . $ciel['email'] . ' je zmenená.');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        }
        return $this->presmeruj('pouzivatelia');
    }

    /** @param array<string, mixed> $ja */
    private function blokovat(Poziadavka $p, array $ja): Odpoved
    {
        try {
            $ciel = $this->cielovy($p, $ja);
            $zablokovat = $p->post('zablokovat') === '1';
            if ($zablokovat && $ciel['rola'] === 'hlavny_admin') {
                $this->overNiePoslednyHlavny($ciel);
            }
            $this->pouzivatelia->nastavZablokovanie((int) $ciel['id'], $zablokovat);
            if ($zablokovat) {
                $this->tokeny->zrus((int) $ciel['id']);
            }
            $this->relacia->nastavSpravu('Používateľ ' . $ciel['email'] . ($zablokovat ? ' je zablokovaný.' : ' je odblokovaný.'));
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        }
        return $this->presmeruj('pouzivatelia');
    }

    /**
     * @param array<string, mixed> $ja
     * @return array<string, mixed>
     */
    private function cielovy(Poziadavka $p, array $ja): array
    {
        $id = filter_var($p->post('id'), FILTER_VALIDATE_INT);
        $ciel = $id === false ? null : $this->pouzivatelia->najdi($id);
        if ($ciel === null) {
            throw new DomainException('Používateľ neexistuje.');
        }
        if ((int) $ciel['id'] === (int) $ja['id']) {
            throw new DomainException('Vlastný účet takto meniť nemôžete.');
        }
        return $ciel;
    }

    /** @param array<string, mixed> $ciel */
    private function overNiePoslednyHlavny(array $ciel): void
    {
        $aktivny = (int) $ciel['zablokovany'] === 0 && $ciel['heslo_hash'] !== null;
        if ($aktivny && $this->pouzivatelia->pocetAktivnychHlavnych() <= 1) {
            throw new DomainException('Musí ostať aspoň jeden hlavný admin.');
        }
    }

    private function odkaz(string $akcia, string $token): string
    {
        return rtrim($this->adminUrl, '/') . '/?a=' . $akcia . '&t=' . $token;
    }

    private function presmeruj(string $akcia): Odpoved
    {
        return Odpoved::presmeruj($this->cesta . ($akcia === 'prehlad' ? '' : '?a=' . $akcia));
    }

    /** @param array<string, mixed>|null $ja */
    private function stranka(string $titul, string $obsah, ?array $ja = null, int $status = 200): Odpoved
    {
        $sekcia = match ($titul) { 'Prehľad' => '', 'Používatelia' => 'pouzivatelia', default => '-' };
        return new Odpoved($status, Sablony::stranka($titul, $obsah, $this->cesta, $this->relacia->csrfToken(), $ja, $sekcia));
    }
}

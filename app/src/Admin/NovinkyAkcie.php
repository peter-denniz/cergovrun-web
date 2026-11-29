<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Obsah\Clanok;
use Cergovrun\Obsah\Novinky;
use Cergovrun\Obsah\Zverejnenie;
use DomainException;
use Throwable;

/**
 * Akcie Noviniek (krok 5). Metódu, CSRF a oprávnenie overí Aplikacia::spracuj pred zavolaním;
 * tu je len práca s článkom. Chyby pre používateľa = DomainException alebo zlyhané zverejnenie (zapíše sa do logu).
 */
final class NovinkyAkcie
{
    /** akcia => [metódy, oprávnenie]; Aplikacia ich pridá do svojej tabuľky. */
    public const AKCIE = [
        'novinky' => [['GET'], 'novinky'],
        'novinka' => [['GET'], 'novinky'],
        'novinka_uloz' => [['POST'], 'novinky'],
        'novinka_stiahnut' => [['POST'], 'novinky'],
        'novinka_zahodit' => [['POST'], 'novinky'],
        'novinka_zmazat' => [['POST'], 'novinky'],
        'zverejnit_web' => [['POST'], 'novinky'],
        'nahlad_subor' => [['GET'], 'novinky'],
    ];

    /** Typy súborov, ktoré náhľad vydá (ostatné = 404). */
    public const TYPY = [
        'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8', 'svg' => 'image/svg+xml', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'ico' => 'image/x-icon', 'woff2' => 'font/woff2',
        'gpx' => 'application/gpx+xml', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8',
    ];

    /** CSP náhľadu: web potrebuje vlastné skripty a Google Fonts; inline skripty nie (JSON blok sa nespúšťa). */
    public const CSP_NAHLADU = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com;"
        . " font-src 'self' https://fonts.gstatic.com; img-src 'self' data: https:; connect-src 'self'; frame-ancestors 'none';"
        . " form-action 'none'; base-uri 'self'";

    public function __construct(
        private readonly Novinky $novinky,
        private readonly Zverejnenie $zverejnenie,
        private readonly string $zdroj,
        private readonly Relacia $relacia,
        private readonly string $cesta,
        private readonly string $adminUrl,
        private readonly ?MediaAkcie $media = null,
    ) {
    }

    /** @param array<string, mixed> $ja */
    public function spracuj(string $akcia, Poziadavka $p, array $ja): Odpoved
    {
        return match ($akcia) {
            'novinky' => $this->zoznam($p, $ja),
            'novinka' => $this->editor($p, $ja),
            'novinka_uloz' => $this->uloz($p, $ja),
            'novinka_stiahnut' => $this->zmenaStavu($p, $ja, 'stiahnut'),
            'novinka_zahodit' => $this->zmenaStavu($p, $ja, 'zahodit'),
            'novinka_zmazat' => $this->zmenaStavu($p, $ja, 'zmazat'),
            'zverejnit_web' => $this->zverejnitWeb(),
            'nahlad_subor' => $this->nahladSubor($p),
        };
    }

    /** @return array{zverejnene:int, koncept:int, zmeny:int} */
    public function pocty(): array
    {
        return $this->novinky->pocty();
    }

    /** Adresa náhľadov: <admin_url>index.php/nahlad/ (súbory vydáva nahlad_subor, Web prevedie cestu). */
    public function adresaNahladu(): string
    {
        return rtrim($this->adminUrl, '/') . '/index.php/nahlad/';
    }

    /** @return list<string> cesty fotiek pre výber hlavnej fotky (galeria/… z repa, media/… z knižnice) */
    public function obrazky(): array
    {
        return array_map('strval', array_keys($this->obrazkySPopisom()));
    }

    /** @return array<string, string> [cesta na webe (media/subory/…) => názov] súbory knižnice pre tlačidlo „Odkaz na súbor“ v editore textu */
    public function suborySPopisom(): array
    {
        return $this->media?->suborySPopisom() ?? [];
    }

    /** @return array<string, string> [cesta => text v zozname] */
    public function obrazkySPopisom(): array
    {
        $von = [];
        foreach (scandir($this->zdroj . '/galeria') ?: [] as $f) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(jpe?g|png|webp)$/Di', $f) && is_file($this->zdroj . '/galeria/' . $f)) {
                $von['galeria/' . $f] = 'galeria/' . $f;
            }
        }
        return $von + ($this->media?->fotkyPreClanok() ?? []);
    }

    /** @param array<string, mixed> $ja */
    private function zoznam(Poziadavka $p, array $ja): Odpoved
    {
        $stav = in_array($p->get('stav'), ['koncept', 'zverejnene'], true) ? $p->get('stav') : '';
        $hladat = mb_substr($p->get('q'), 0, 100);
        $obsah = Sablony::flash($this->relacia->vezmiSpravu())
            . SablonyNovinky::zoznam($this->cesta, $this->relacia->csrfToken(), $this->novinky->zoznam($hladat, $stav), $hladat, $stav);
        return $this->stranka('Novinky', $obsah, $ja);
    }

    /** @param array<string, mixed> $ja */
    private function editor(Poziadavka $p, array $ja): Odpoved
    {
        if ($p->get('id') === '') {
            return $this->formular($ja, ['ukazka' => '', 'kategoria' => 'Klub'], [], null);
        }
        $clanok = $this->najdi($p->get('id'));
        if ($clanok === null) {
            return $this->stranka('Článok neexistuje', '<p><a href="' . Sablony::e($this->cesta) . '?a=novinky">Späť na zoznam</a></p>', $ja, 404);
        }
        $nahlad = null;
        $pid = $p->get('nahlad');
        if (preg_match('/^[0-9a-f]{32}$/D', $pid) && $this->relacia->smieNahlad($pid)) {
            $nahlad = $this->adresaNahladu() . $pid . '/' . $this->zverejnenie->priecinokWebu('klub') . '/novinky/#'
                . rawurlencode((string) ($clanok['data']['slug'] ?? ''));
        }
        return $this->formular($ja, Clanok::doFormulara($clanok['data']), [], $clanok, Sablony::flash($this->relacia->vezmiSpravu()), $nahlad);
    }

    /** @param array<string, mixed> $ja */
    private function uloz(Poziadavka $p, array $ja): Odpoved
    {
        $krok = in_array($p->post('krok'), ['ulozit', 'nahlad', 'zverejnit'], true) ? $p->post('krok') : 'ulozit';
        $kto = (int) $ja['id'];
        $clanok = null;
        if ($p->post('id') !== '') {
            $clanok = $this->najdi($p->post('id'));
            if ($clanok === null) {
                return $this->stranka('Článok neexistuje', '<p><a href="' . Sablony::e($this->cesta) . '?a=novinky">Späť na zoznam</a></p>', $ja, 404);
            }
        }
        $form = $p->post;
        if ($this->media !== null && trim($p->post('obrazok_popis')) === '' && str_starts_with($p->post('obrazok'), 'media/')) {
            $form['obrazok_popis'] = $this->media->popisFotky($p->post('obrazok')); // popis z knižnice fotiek
        }
        [$data, $chyby] = Clanok::zFormulara($form, $clanok['data'] ?? null, $this->obrazky());
        $hodnoty = array_map(static fn (mixed $v): string => is_string($v) ? $v : '', array_intersect_key($p->post, array_flip(Clanok::KLUCE)));
        $hodnoty['ukazka'] = $p->post('ukazka') === '1' ? '1' : '';
        if ($clanok !== null) {
            $hodnoty['slug'] = (string) ($clanok['data']['slug'] ?? '');
            $clanok['verzia'] = (int) $p->post('verzia'); // formulár ostane na verzii, ktorú používateľ otvoril
        }
        if ($data === null) {
            return $this->formular($ja, $hodnoty, $chyby, $clanok, Sablony::sprava('Článok sa neuložil, opravte označené polia.', true), null, 422);
        }
        try {
            if ($clanok === null) {
                $id = $this->novinky->vytvor($data, $kto);
            } else {
                $id = $clanok['id'];
                $this->novinky->uloz($id, $data, (int) $p->post('verzia'), $kto);
            }
        } catch (DomainException $e) {
            return $this->formular($ja, $hodnoty, [], $clanok, Sablony::sprava($e->getMessage(), true), null, 409);
        }

        $kam = '?a=novinka&id=' . $id;
        if ($krok === 'nahlad') {
            try {
                $pid = $this->zverejnenie->nahlad($id, (string) $this->novinky->pracovnaVerzia($id), $this->adresaNahladu());
                $this->relacia->pridajNahlad($pid);
                $this->relacia->nastavSpravu('Koncept je uložený.');
                $kam .= '&nahlad=' . $pid;
            } catch (Throwable $e) {
                self::log($e);
                $this->relacia->nastavSpravu('!Koncept je uložený, ale náhľad sa nepodarilo pripraviť.');
            }
        } elseif ($krok === 'zverejnit') {
            $this->zverejnit(fn () => $this->novinky->oznacZverejnene($id, $kto), 'Článok je zverejnený na webe.',
                'Článok je uložený, ale zverejnenie zlyhalo, na webe sa nič nezmenilo. Skúste to znova alebo kontaktujte správcu.');
        } else {
            $this->relacia->nastavSpravu($clanok !== null && $clanok['stav'] === 'zverejnene'
                ? 'Zmeny sú uložené ako koncept. Na webe sa prejavia po zverejnení.'
                : 'Koncept je uložený.');
        }
        return Odpoved::presmeruj($this->cesta . $kam);
    }

    /** @param array<string, mixed> $ja */
    private function zmenaStavu(Poziadavka $p, array $ja, string $zmena): Odpoved
    {
        $kto = (int) $ja['id'];
        $clanok = $this->najdi($p->post('id'));
        if ($clanok === null) {
            $this->relacia->nastavSpravu('!Článok neexistuje.');
            return Odpoved::presmeruj($this->cesta . '?a=novinky');
        }
        $id = $clanok['id'];
        try {
            if ($zmena === 'stiahnut') {
                if ($clanok['stav'] !== 'zverejnene') {
                    throw new DomainException('Článok nie je zverejnený.');
                }
                $this->zverejnit(fn () => $this->novinky->stiahni($id, $kto), 'Článok je stiahnutý z webu, ostal ako koncept.',
                    'Stiahnutie z webu zlyhalo, na webe sa nič nezmenilo.');
            } elseif ($zmena === 'zahodit') {
                $this->novinky->zahodZmeny($id, $kto);
                $this->relacia->nastavSpravu('Neuverejnené zmeny sú zahodené.');
            } else {
                $this->novinky->zmaz($id, $kto);
                $this->relacia->nastavSpravu('Koncept je zmazaný.');
                return Odpoved::presmeruj($this->cesta . '?a=novinky');
            }
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        }
        return Odpoved::presmeruj($this->cesta . '?a=novinka&id=' . $id);
    }

    private function zverejnitWeb(): Odpoved
    {
        $this->zverejnit(null, 'Web je znova vygenerovaný zo zverejnených článkov.', 'Zverejnenie zlyhalo, na webe sa nič nezmenilo.');
        return Odpoved::presmeruj($this->cesta . '?a=novinky');
    }

    /** @param (\Closure(): void)|null $zmena */
    private function zverejnit(?\Closure $zmena, string $ok, string $chyba): void
    {
        try {
            $this->zverejnenie->zverejni($zmena);
            $this->relacia->nastavSpravu($ok);
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            self::log($e);
            $this->relacia->nastavSpravu('!' . $chyba);
        }
    }

    /** Súbor náhľadu: p = <id náhľadu>/<cesta>. Len náhľady tejto relácie, len známe typy, nič mimo priečinka. */
    private function nahladSubor(Poziadavka $p): Odpoved
    {
        $nenajdene = new Odpoved(404, 'Nenájdené', ['Content-Type' => 'text/plain; charset=utf-8']);
        $cesta = $p->get('p');
        if (!preg_match('~^([0-9a-f]{32})/(.*)$~Ds', $cesta, $m) || !$this->relacia->smieNahlad($m[1])) {
            return $nenajdene;
        }
        $casti = $m[2] === '' ? [] : explode('/', $m[2]);
        $adresar = $m[2] === '' || str_ends_with($m[2], '/');
        $casti = array_values(array_filter($casti, static fn (string $c): bool => $c !== ''));
        foreach ($casti as $c) {
            if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]*$/D', $c)) {
                return $nenajdene; // aj .., skryté súbory (.htaccess) a spätné lomky
            }
        }
        $zaklad = realpath($this->zverejnenie->priecinokNahladu($m[1]));
        if ($zaklad === false) {
            return new Odpoved(410, 'Náhľad vypršal, pripravte ho znova.', ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $subor = $zaklad . ($casti === [] ? '' : DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $casti));
        if (is_dir($subor)) {
            if (!$adresar) {
                return Odpoved::presmeruj($this->cesta . 'index.php/nahlad/' . $cesta . '/');
            }
            $subor .= DIRECTORY_SEPARATOR . 'index.html';
        }
        $skutocny = realpath($subor);
        $pripona = strtolower(pathinfo($subor, PATHINFO_EXTENSION));
        if ($skutocny === false || !is_file($skutocny) || !str_starts_with($skutocny, $zaklad . DIRECTORY_SEPARATOR)
            || !isset(self::TYPY[$pripona])) {
            return $nenajdene;
        }
        return new Odpoved(200, (string) file_get_contents($skutocny), [
            'Content-Type' => self::TYPY[$pripona],
            'Content-Security-Policy' => self::CSP_NAHLADU,
            'X-Frame-Options' => 'DENY',
        ]);
    }

    /** @return array{id:int, stav:string, verzia:int, ma_koncept:bool, data:array<string, mixed>, kluc:string}|null */
    private function najdi(string $id): ?array
    {
        $cislo = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $cislo === false ? null : $this->novinky->najdi($cislo);
    }

    /**
     * @param array<string, mixed> $ja
     * @param array<string, string> $hodnoty
     * @param array<string, string> $chyby
     * @param array<string, mixed>|null $clanok
     */
    private function formular(array $ja, array $hodnoty, array $chyby, ?array $clanok, string $sprava = '',
        ?string $nahlad = null, int $status = 200): Odpoved
    {
        $titul = $clanok === null ? 'Nový článok' : 'Úprava článku';
        $obsah = $sprava . SablonaClanku::formular($this->cesta, $this->relacia->csrfToken(), $hodnoty, $chyby,
            $clanok === null ? null : ['id' => $clanok['id'], 'stav' => $clanok['stav'], 'verzia' => $clanok['verzia'], 'ma_koncept' => $clanok['ma_koncept']],
            $this->obrazkySPopisom(), Clanok::KATEGORIE, $nahlad, Roly::smie((string) ($ja['rola'] ?? ''), 'historia'), $this->suborySPopisom());
        return $this->stranka($titul, $obsah, $ja, $status, ['editor.js']);
    }

    /**
     * @param array<string, mixed> $ja
     * @param list<string> $skripty
     */
    private function stranka(string $titul, string $obsah, array $ja, int $status = 200, array $skripty = []): Odpoved
    {
        return new Odpoved($status, Sablony::stranka($titul, $obsah, $this->cesta, $this->relacia->csrfToken(), $ja, 'novinky', $skripty));
    }

    private static function log(Throwable $e): void
    {
        error_log('Administrácia Čergovrun (novinky): ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
    }
}

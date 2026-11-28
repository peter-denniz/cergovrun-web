<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Generator\Generator;
use Cergovrun\Generator\NovyPretek;
use Cergovrun\Generator\VlastnaStranka;
use Cergovrun\Obsah\Preteky;
use Cergovrun\Obsah\VlastnaFormular;
use Cergovrun\Obsah\VlastneStranky;
use Cergovrun\Obsah\Zverejnenie;
use DomainException;
use Throwable;

/**
 * Akcie vlastných stránok z blokov (úprava 8). Metódu, CSRF a oprávnenie z AKCIE overí Aplikacia::spracuj:
 * vytvoriť, skryť a zmeniť adresu = admin (`nova_stranka`), obsah blokov = aj redaktor (`texty_stranok`),
 * zmazať = hlavný admin (`stranky_zmazat`). Prvé zverejnenie konceptu (stránka sa objaví na webe) je tiež len pre admina;
 * redaktor zverejňuje zmeny už zverejnenej stránky.
 */
final class VlastneAkcie
{
    public const AKCIE = [
        'vlastna_nova' => [['GET'], 'nova_stranka'],
        'vlastna_vytvor' => [['POST'], 'nova_stranka'],
        'vlastna' => [['GET'], 'texty_stranok'],
        'vlastna_uloz' => [['POST'], 'texty_stranok'],
        'vlastna_zahodit' => [['POST'], 'texty_stranok'],
        'vlastna_adresa' => [['POST'], 'nova_stranka'],
        'vlastna_skryt' => [['POST'], 'nova_stranka'],
        'vlastna_zmazat' => [['POST'], 'stranky_zmazat'],
    ];

    public function __construct(
        private readonly VlastneStranky $stranky,
        private readonly Zverejnenie $zverejnenie,
        private readonly string $zdroj,
        private readonly Relacia $relacia,
        private readonly string $cesta,
        private readonly string $adresaNahladu,
        private readonly ?NovinkyAkcie $novinky = null,
        private readonly ?MediaAkcie $media = null,
        private readonly ?Preteky $preteky = null,
    ) {
    }

    /** @param array<string, mixed> $ja */
    public function spracuj(string $akcia, Poziadavka $p, array $ja): Odpoved
    {
        return match ($akcia) {
            'vlastna_nova' => $this->stranka('Nová stránka', SablonaVlastnej::nova($this->cesta, $this->relacia->csrfToken(), [], []), $ja),
            'vlastna_vytvor' => $this->vytvor($p, $ja),
            'vlastna' => $this->editor($p, $ja),
            'vlastna_uloz' => $this->uloz($p, $ja),
            'vlastna_zahodit' => $this->zahodit($p, $ja),
            'vlastna_adresa' => $this->adresa($p, $ja),
            'vlastna_skryt' => $this->skryt($p, $ja),
            'vlastna_zmazat' => $this->zmazat($p, $ja),
        };
    }

    /** Časť zoznamu Stránky. @param array<string, mixed> $ja */
    public function zoznam(array $ja): string
    {
        $adresy = [];
        foreach (VlastneStranky::WEBY as $w) {
            $adresy[$w] = $this->zverejnenie->adresaWebu($w);
        }
        return SablonaVlastnej::zoznam($this->cesta, $this->stranky->zoznam(), Roly::smie((string) ($ja['rola'] ?? ''), 'nova_stranka'), $adresy);
    }

    /** @return array{zverejnene:int, zmeny:int} */
    public function pocty(): array
    {
        return $this->stranky->pocty();
    }

    /** @param array<string, mixed> $ja */
    private function vytvor(Poziadavka $p, array $ja): Odpoved
    {
        $h = ['web' => $p->post('web'), 'nazov' => trim($p->post('nazov')), 'slug' => trim($p->post('slug'))];
        $chyby = [];
        if (!in_array($h['web'], VlastneStranky::WEBY, true)) {
            $chyby['web'] = 'Vyberte web.';
        }
        if ($h['nazov'] === '' || mb_strlen($h['nazov']) > VlastnaFormular::MAX['nazov']) {
            $chyby['nazov'] = 'Zadajte nadpis stránky (najviac ' . VlastnaFormular::MAX['nazov'] . ' znakov).';
        }
        $slug = $h['slug'] !== '' ? $h['slug'] : NovyPretek::slugZNazvu($h['nazov']);
        if ($chyby === []) {
            $chyba = $this->chybaAdresy($h['web'], $slug, null);
            if ($chyba !== null) {
                $chyby['slug'] = $chyba;
                $h['slug'] = $slug;
            }
        }
        if ($chyby !== []) {
            return $this->stranka('Nová stránka', SablonaVlastnej::nova($this->cesta, $this->relacia->csrfToken(), $h, $chyby), $ja, 422);
        }
        try {
            $id = $this->stranky->vytvor($h['web'], $slug, $h['nazov'], (int) $ja['id']);
        } catch (DomainException $e) {
            return $this->stranka('Nová stránka', SablonaVlastnej::nova($this->cesta, $this->relacia->csrfToken(), $h, ['slug' => $e->getMessage()]), $ja, 409);
        }
        $this->relacia->nastavSpravu('Stránka je vytvorená ako koncept (na webe zatiaľ nie je). Pridajte bloky a zverejnite ju.');
        return Odpoved::presmeruj($this->cesta . '?a=vlastna&id=' . $id);
    }

    /** @param array<string, mixed> $ja */
    private function editor(Poziadavka $p, array $ja): Odpoved
    {
        $s = $this->najdi($p->get('id'));
        if ($s === null) {
            return $this->neexistuje($ja);
        }
        $nahlady = [];
        $pid = $p->get('nahlad');
        if (preg_match('/^[0-9a-f]{32}$/D', $pid) === 1 && $this->relacia->smieNahlad($pid)) {
            $nahlady[] = ['otvoriť náhľad', $this->adresaNahladu . $pid . '/' . $this->zverejnenie->priecinokWebu($s['web']) . '/' . $s['slug'] . '/'];
        }
        return $this->formular($ja, $s, VlastnaFormular::model($s['data']), [], $nahlady, Sablony::flash($this->relacia->vezmiSpravu()));
    }

    /** @param array<string, mixed> $ja */
    private function uloz(Poziadavka $p, array $ja): Odpoved
    {
        $s = $this->najdi($p->post('id'));
        if ($s === null) {
            return $this->neexistuje($ja);
        }
        $s['verzia'] = max(0, (int) $p->post('verzia')); // formulár ostane na verzii, ktorú používateľ otvoril
        $model = VlastnaFormular::zPostu($p->post);
        $akcia = $p->post('akcia');
        if (preg_match('/^(hore|dole|odobrat):(\d{1,2})$/D', $akcia, $m) === 1 || $akcia === 'pridat') {
            $b = &$model['bloky'];
            $i = (int) ($m[2] ?? 0);
            if ($akcia === 'pridat') {
                if (count($b) < VlastnaFormular::MAX_BLOKOV) {
                    $b[] = array_fill_keys(VlastnaStranka::POLIA_BLOKU, '');
                }
            } elseif (isset($b[$i])) {
                if ($m[1] === 'odobrat') {
                    array_splice($b, $i, 1);
                } elseif ($m[1] === 'hore' && $i > 0) {
                    [$b[$i - 1], $b[$i]] = [$b[$i], $b[$i - 1]];
                } elseif ($m[1] === 'dole' && $i < count($b) - 1) {
                    [$b[$i + 1], $b[$i]] = [$b[$i], $b[$i + 1]];
                }
            }
            unset($b);
            return $this->formular($ja, $s, $model, [], [], '', 'Bloky sú zmenené len vo formulári. Uložte ich tlačidlom „Uložiť koncept“ alebo „Zverejniť“.');
        }
        $krok = in_array($p->post('krok'), ['ulozit', 'nahlad', 'zverejnit'], true) ? $p->post('krok') : 'ulozit';
        [$data, $chyby] = VlastnaFormular::over($model, $this->obrazky(), $this->subory());
        if ($data === null) {
            return $this->formular($ja, $s, $model, $chyby, [], '', '', 422);
        }
        $kto = (int) $ja['id'];
        $kam = '?a=vlastna&id=' . $s['id'];
        try {
            $this->stranky->uloz($s['id'], $data, $s['verzia'], $kto);
        } catch (DomainException $e) {
            return $this->formular($ja, $s, $model, [], [], Sablony::sprava($e->getMessage(), true), '', 409);
        }
        if ($krok === 'nahlad') {
            try {
                $pid = $this->zverejnenie->nahlad($s['id'], (string) $this->stranky->pracovna($s['id']), $this->adresaNahladu);
                $this->relacia->pridajNahlad($pid);
                $this->relacia->nastavSpravu('Koncept je uložený.');
                $kam .= '&nahlad=' . $pid;
            } catch (Throwable $e) {
                self::log($e);
                $this->relacia->nastavSpravu('!Koncept je uložený, ale náhľad sa nepodarilo pripraviť.');
            }
        } elseif ($krok === 'zverejnit') {
            if ($s['stav'] !== 'zverejnene' && !Roly::smie((string) ($ja['rola'] ?? ''), 'nova_stranka')) {
                $this->relacia->nastavSpravu('!Koncept je uložený. Prvé zverejnenie novej stránky robí admin.');
            } else {
                try {
                    $this->zverejnenie->zverejni(fn () => $this->stranky->oznacZverejnene($s['id'], $kto));
                    $this->relacia->nastavSpravu('Stránka je zverejnená na webe.');
                } catch (DomainException $e) {
                    $this->relacia->nastavSpravu('!' . $e->getMessage());
                } catch (Throwable $e) {
                    self::log($e);
                    $this->relacia->nastavSpravu('!Stránka je uložená, ale zverejnenie zlyhalo, na webe sa nič nezmenilo. Skúste to znova alebo kontaktujte správcu.');
                }
            }
        } else {
            $this->relacia->nastavSpravu($s['stav'] === 'zverejnene' ? 'Zmeny sú uložené ako koncept. Na webe sa prejavia po zverejnení.' : 'Koncept je uložený.');
        }
        return Odpoved::presmeruj($this->cesta . $kam);
    }

    /** @param array<string, mixed> $ja */
    private function zahodit(Poziadavka $p, array $ja): Odpoved
    {
        $s = $this->najdi($p->post('id'));
        if ($s === null) {
            return $this->neexistuje($ja);
        }
        try {
            $this->stranky->zahodZmeny($s['id'], (int) $ja['id']);
            $this->relacia->nastavSpravu('Neuverejnené zmeny sú zahodené.');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        }
        return Odpoved::presmeruj($this->cesta . '?a=vlastna&id=' . $s['id']);
    }

    /** @param array<string, mixed> $ja */
    private function adresa(Poziadavka $p, array $ja): Odpoved
    {
        $s = $this->najdi($p->post('id'));
        if ($s === null) {
            return $this->neexistuje($ja);
        }
        $slug = trim($p->post('slug'));
        $verzia = (int) $p->post('verzia');
        if ($slug === $s['slug']) {
            return Odpoved::presmeruj($this->cesta . '?a=vlastna&id=' . $s['id']);
        }
        $chyba = $this->chybaAdresy($s['web'], $slug, $s['slug']);
        if ($chyba !== null) {
            $s['verzia'] = $verzia;
            return $this->formular($ja, $s, VlastnaFormular::model($s['data']), ['slug' => $chyba], [], '', '', 422);
        }
        $zmena = fn () => $this->stranky->zmenAdresu($s['id'], $slug, $verzia, (int) $ja['id']);
        try {
            if ($s['stav'] === 'zverejnene') {
                $this->zverejnenie->zverejni($zmena);
            } else {
                $zmena();
            }
            $this->relacia->nastavSpravu('Adresa je zmenená na „' . $slug . '“.' . ($s['stav'] === 'zverejnene' ? ' Web je zverejnený znova.' : ''));
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            self::log($e);
            $this->relacia->nastavSpravu('!Zmena adresy zlyhala, na webe sa nič nezmenilo.');
        }
        return Odpoved::presmeruj($this->cesta . '?a=vlastna&id=' . $s['id']);
    }

    /** @param array<string, mixed> $ja */
    private function skryt(Poziadavka $p, array $ja): Odpoved
    {
        $s = $this->najdi($p->post('id'));
        if ($s === null) {
            return $this->neexistuje($ja);
        }
        try {
            $this->zverejnenie->zverejni(fn () => $this->stranky->stiahni($s['id'], (int) $ja['id']));
            $this->relacia->nastavSpravu('Stránka je skrytá z webu (je znova koncept). Ak bola v menu, z menu zmizla.');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            self::log($e);
            $this->relacia->nastavSpravu('!Skrytie zlyhalo, na webe sa nič nezmenilo. Skúste to znova alebo kontaktujte správcu.');
        }
        return Odpoved::presmeruj($this->cesta . '?a=vlastna&id=' . $s['id']);
    }

    /** @param array<string, mixed> $ja */
    private function zmazat(Poziadavka $p, array $ja): Odpoved
    {
        $s = $this->najdi($p->post('id'));
        if ($s === null) {
            return $this->neexistuje($ja);
        }
        if ($p->post('potvrdit') !== '1') {
            $this->relacia->nastavSpravu('!Zmazanie treba potvrdiť zaškrtnutím políčka.');
            return Odpoved::presmeruj($this->cesta . '?a=vlastna&id=' . $s['id']);
        }
        $zmaz = fn () => $this->stranky->zmaz($s['id'], (int) $ja['id']);
        try {
            if ($s['stav'] === 'zverejnene') {
                $this->zverejnenie->zverejni($zmaz);
            } else {
                $zmaz();
            }
            $this->relacia->nastavSpravu('Stránka je zmazaná. Vrátiť ju môžete v Histórii.');
            return Odpoved::presmeruj($this->cesta . '?a=stranky');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            self::log($e);
            $this->relacia->nastavSpravu('!Zmazanie zlyhalo, na webe sa nič nezmenilo.');
        }
        return Odpoved::presmeruj($this->cesta . '?a=vlastna&id=' . $s['id']);
    }

    /**
     * Chyba adresy na webe $web: vyhradené adresy (ako nový pretek, aj Netlify ukážka), výstupy webu, preteky v podpriečinku
     * klubu (aj koncepty) a ostatné vlastné stránky webu. $terajsi = súčasná adresa stránky (pri zmene adresy).
     */
    private function chybaAdresy(string $web, string $slug, ?string $terajsi): ?string
    {
        $g = new Generator($this->zdroj);
        $stranky = $g->stranky();
        $rezervovane = [...NovyPretek::rezervovane($stranky, NovyPretek::webyAjNetlify($g, $this->zdroj)),
            ...VlastnaStranka::obsadene(is_array($stranky[$web] ?? null) ? $stranky[$web] : [])];
        $obsadene = array_values(array_filter($this->stranky->slugy($web), static fn (string $x): bool => $x !== $terajsi));
        if ($web === 'klub') {
            $obsadene = [...$obsadene, ...($this->preteky?->slugy() ?? [])];
        }
        return VlastnaFormular::chybaAdresy($slug, $rezervovane, $obsadene);
    }

    /** @return array<string, string> [cesta => popis] obrázky z galéria/ a knižnice médií */
    private function obrazky(): array
    {
        return $this->novinky?->obrazkySPopisom() ?? [];
    }

    /** @return array<string, string> [cesta => popis] súbory z knižnice médií */
    private function subory(): array
    {
        return $this->media?->suborySPopisom() ?? [];
    }

    /** @return array{id:int, web:string, kluc:string, slug:string, stav:string, verzia:int, ma_koncept:bool, data:array<string, mixed>}|null */
    private function najdi(string $id): ?array
    {
        $cislo = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $cislo === false ? null : $this->stranky->najdi($cislo);
    }

    /**
     * @param array<string, mixed> $ja
     * @param array{id:int, web:string, slug:string, stav:string, verzia:int, ma_koncept:bool} $s
     * @param array{nazov:string, uvod:string, bloky:list<array<string, string>>} $model
     * @param array<string, string> $chyby
     * @param list<array{0:string, 1:string}> $nahlady
     */
    private function formular(array $ja, array $s, array $model, array $chyby, array $nahlady, string $sprava, string $info = '', int $status = 200): Odpoved
    {
        $rola = (string) ($ja['rola'] ?? '');
        $obsah = $sprava . SablonaVlastnej::editor($this->cesta, $this->relacia->csrfToken(), $s, $model, $chyby, $this->obrazky(), $this->subory(), $nahlady,
            $this->zverejnenie->adresaWebu($s['web']) . $s['slug'] . '/',
            ['admin' => Roly::smie($rola, 'nova_stranka'), 'hlavny' => Roly::smie($rola, 'stranky_zmazat'), 'historia' => Roly::smie($rola, 'historia')], $info);
        return $this->stranka('Vlastná stránka: ' . ($model['nazov'] !== '' ? $model['nazov'] : $s['slug']), $obsah, $ja, $status);
    }

    /** @param array<string, mixed> $ja */
    private function neexistuje(array $ja): Odpoved
    {
        return $this->stranka('Stránka neexistuje', '<p><a href="' . Sablony::e($this->cesta) . '?a=stranky">Späť na stránky</a></p>', $ja, 404);
    }

    /** @param array<string, mixed> $ja */
    private function stranka(string $titul, string $obsah, array $ja, int $status = 200): Odpoved
    {
        return new Odpoved($status, Sablony::stranka($titul, $obsah, $this->cesta, $this->relacia->csrfToken(), $ja, 'stranky', ['editor.js']));
    }

    private static function log(Throwable $e): void
    {
        error_log('Administrácia Čergovrun (vlastné stránky): ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
    }
}

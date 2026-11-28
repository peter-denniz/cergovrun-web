<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Generator\Generator;
use Cergovrun\Generator\Vzhlad;
use Cergovrun\Obsah\Nastavenia;
use Cergovrun\Obsah\Zverejnenie;
use Closure;
use DomainException;
use Throwable;

/**
 * Akcie Vzhľadu webu (krok 11): menu každého webu a spoločná pätička. Metódu, CSRF a oprávnenie (`vzhlad`, admin)
 * overí Aplikacia::spracuj pred zavolaním. Uloženie = zmena v DB + zverejnenie webov v jednej transakcii
 * (Zverejnenie::zverejni), takže pri chybe generovania sa nič nezmení. Zmeny sa zapisujú do histórie a dajú sa vrátiť.
 * Poradie položiek menu bez JavaScriptu: tlačidlá ↑ ↓ pošlú formulár, server riadky prehodí a vykreslí ho znova (neukladá).
 */
final class VzhladAkcie
{
    /** akcia => [metódy, oprávnenie]; Aplikacia ich pridá do svojej tabuľky. */
    public const AKCIE = [
        'vzhlad' => [['GET'], 'vzhlad'],
        'vzhlad_menu' => [['POST'], 'vzhlad'],
        'vzhlad_patika' => [['POST'], 'vzhlad'],
        'vzhlad_vratit' => [['POST'], 'vzhlad'],
    ];

    private const NAZVY_WEBOV = ['klub' => 'Klub (cergovrun.sk)', 'hreben' => 'Beh hrebeňom Čergova', 'umirak' => 'Čergovský umirak'];

    public function __construct(
        private readonly Nastavenia $nastavenia,
        private readonly Zverejnenie $zverejnenie,
        private readonly string $zdroj,
        private readonly Relacia $relacia,
        private readonly string $cesta,
    ) {
    }

    /** @param array<string, mixed> $ja */
    public function spracuj(string $akcia, Poziadavka $p, array $ja): Odpoved
    {
        $web = $this->web($akcia === 'vzhlad' ? $p->get('web') : $p->post('web'));
        return match ($akcia) {
            'vzhlad' => $this->zobraz($ja, $web),
            'vzhlad_menu' => $this->menu($p, $ja, $web),
            'vzhlad_patika' => $this->patika($p, $ja, $web),
            'vzhlad_vratit' => $this->vratit($p, $ja, $web),
        };
    }

    /** Web z parametra; neznámy alebo prázdny = prvý web. */
    private function web(string $kluc): string
    {
        $weby = $this->weby();
        return isset($weby[$kluc]) ? $kluc : (string) array_key_first($weby);
    }

    /** @return array<string, string> kľúč webu => názov (podľa stranky.json) */
    private function weby(): array
    {
        $von = [];
        foreach (array_keys((new Generator($this->zdroj))->stranky()) as $k) {
            if (!str_starts_with((string) $k, '_')) {
                $von[(string) $k] = self::NAZVY_WEBOV[$k] ?? (string) $k;
            }
        }
        return $von;
    }

    /**
     * @param array<string, mixed> $ja
     * @param list<array{stranka:string, sk:string, en:string}>|null $riadky riadky formulára menu (null = uložené / predvolené)
     * @param list<string> $chybyMenu
     * @param array<string, mixed>|null $patika model formulára pätičky (null = uložená)
     * @param list<string> $chybyPatika
     */
    private function zobraz(array $ja, string $web, ?array $riadky = null, array $chybyMenu = [], string $info = '',
        ?array $patika = null, array $chybyPatika = [], int $status = 200): Odpoved
    {
        $ulozene = $this->nastavenia->menu($web);
        $ulozenaPatika = $this->nastavenia->patika();
        $obsah = Sablony::flash($this->relacia->vezmiSpravu()) . SablonaVzhladu::stranka(
            $this->cesta, $this->relacia->csrfToken(), $this->weby(), $web,
            $riadky ?? $ulozene ?? Vzhlad::predvoleneMenu(), $ulozene !== null, $chybyMenu, $info,
            $patika ?? $ulozenaPatika ?? SablonaVzhladu::prazdnaPatika(), $ulozenaPatika !== null, $chybyPatika,
            $this->nastavenia->historia(Nastavenia::KLUC_MENU . $web), $this->nastavenia->historia(Nastavenia::KLUC_PATIKA)
        );
        return new Odpoved($status, Sablony::stranka('Vzhľad webu', $obsah, $this->cesta, $this->relacia->csrfToken(), $ja, 'vzhlad'));
    }

    /** @param array<string, mixed> $ja */
    private function menu(Poziadavka $p, array $ja, string $web): Odpoved
    {
        $akcia = $p->post('akcia');
        $riadky = self::riadky($p->post['polozka'] ?? []);
        if ($akcia === 'reset') {
            return $this->uloz($web, fn () => $this->nastavenia->ulozMenu($web, null, (int) $ja['id']),
                'Menu je vrátené na pôvodné zo šablóny a zverejnené.');
        }
        if (preg_match('/^(hore|dole|odobrat):(\d{1,2})$/D', $akcia, $m) === 1) {
            $i = (int) $m[2];
            if (isset($riadky[$i])) {
                if ($m[1] === 'odobrat') {
                    array_splice($riadky, $i, 1);
                } elseif ($m[1] === 'hore' && $i > 0) {
                    [$riadky[$i - 1], $riadky[$i]] = [$riadky[$i], $riadky[$i - 1]];
                } elseif ($m[1] === 'dole' && $i < count($riadky) - 1) {
                    [$riadky[$i + 1], $riadky[$i]] = [$riadky[$i], $riadky[$i + 1]];
                }
            }
            return $this->zobraz($ja, $web, $riadky, [], 'Poradie je zmenené len vo formulári. Uložte ho tlačidlom „Uložiť a zverejniť menu“.');
        }
        if ($akcia === 'pridat') {
            if (count($riadky) < Vzhlad::MAX_POLOZIEK) {
                $riadky[] = ['typ' => 'stranka', 'stranka' => '', 'url' => '', 'kotva' => '', 'sk' => '', 'en' => ''];
            }
            return $this->zobraz($ja, $web, $riadky);
        }
        [$polozky, $chyby] = Nastavenia::overMenu($p->post['polozka'] ?? []);
        if ($chyby !== []) {
            return $this->zobraz($ja, $web, $riadky, $chyby, '', null, [], 422);
        }
        if ($p->post('vsetky') === '1') {
            // Rovnaké menu na všetkých weboch naraz (inak má každý web vlastné menu a zmena na jednom sa inde neprejaví)
            $weby = array_keys($this->weby());
            return $this->uloz($web, function () use ($weby, $web, $polozky, $ja): void {
                foreach ($weby as $w) {
                    $pre = $polozky;
                    if ($w !== $web) {
                        // prázdny anglický názov neprepíše anglický názov, ktorý tá istá stránka už má v menu iného webu
                        $enDoteraz = [];
                        foreach ($this->nastavenia->menu($w) ?? [] as $stare) {
                            $enDoteraz[Vzhlad::kluc($stare)] = $stare['en'];
                        }
                        foreach ($pre as $i => $p) {
                            if ($p['en'] === '' && ($enDoteraz[Vzhlad::kluc($p)] ?? '') !== '') {
                                $pre[$i]['en'] = $enDoteraz[Vzhlad::kluc($p)];
                            }
                        }
                    }
                    $this->nastavenia->ulozMenu($w, $pre, (int) $ja['id']);
                }
            }, 'Menu je uložené a zverejnené na všetkých weboch.');
        }
        return $this->uloz($web, fn () => $this->nastavenia->ulozMenu($web, $polozky, (int) $ja['id']),
            'Menu webu ' . ($this->weby()[$web] ?? $web) . ' je uložené a zverejnené. Ostatné weby majú vlastné menu.');
    }

    /** @param array<string, mixed> $ja */
    private function patika(Poziadavka $p, array $ja, string $web): Odpoved
    {
        if ($p->post('akcia') === 'reset') {
            return $this->uloz($web, fn () => $this->nastavenia->ulozPatiku(null, (int) $ja['id']),
                'Pätičky sú vrátené na pôvodné zo šablón a zverejnené.');
        }
        [$patika, $chyby, $model] = Nastavenia::overPatiku($p->post);
        if ($chyby !== []) {
            return $this->zobraz($ja, $web, null, [], '', $model, $chyby, 422);
        }
        return $this->uloz($web, fn () => $this->nastavenia->ulozPatiku($patika, (int) $ja['id']),
            $patika === null ? 'Pätička je prázdna, na weboch sú pôvodné pätičky zo šablón.' : 'Pätička je uložená a zverejnená na všetkých weboch.');
    }

    /** @param array<string, mixed> $ja */
    private function vratit(Poziadavka $p, array $ja, string $web): Odpoved
    {
        $id = filter_var($p->post('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->relacia->nastavSpravu('!Záznam histórie neexistuje.');
            return $this->kam($web);
        }
        return $this->uloz($web, fn () => $this->nastavenia->vrat($id, (int) $ja['id']), 'Predošlý stav je vrátený a zverejnený na webe.');
    }

    /** Zmena v DB + zverejnenie v jednej transakcii; správa pre používateľa sa uloží do relácie. */
    private function uloz(string $web, Closure $zmena, string $ok): Odpoved
    {
        try {
            $this->zverejnenie->zverejni($zmena);
            $this->relacia->nastavSpravu($ok);
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            error_log('Administrácia Čergovrun (vzhľad): ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
            $this->relacia->nastavSpravu('!Zmena sa neuložila, zverejnenie zlyhalo a na webe sa nič nezmenilo. Skúste to znova alebo kontaktujte správcu.');
        }
        return $this->kam($web);
    }

    private function kam(string $web): Odpoved
    {
        return Odpoved::presmeruj($this->cesta . '?a=vzhlad&web=' . rawurlencode($web));
    }

    /**
     * Riadky formulára menu ako zoznam (zachová aj nevyplnené, aby sa po chybe nič nestratilo). Dĺžka je obmedzená.
     * @return list<array{stranka:string, sk:string, en:string}>
     */
    private static function riadky(mixed $post): array
    {
        $von = [];
        foreach (is_array($post) ? array_slice(array_values($post), 0, Vzhlad::MAX_POLOZIEK + 4) : [] as $r) {
            $r = is_array($r) ? $r : [];
            $t = static fn (string $k): string => is_string($r[$k] ?? null) ? $r[$k] : '';
            $von[] = ['typ' => in_array($t('typ'), Vzhlad::TYPY, true) ? $t('typ') : 'stranka', 'stranka' => $t('stranka'),
                'url' => $t('url'), 'kotva' => $t('kotva'), 'sk' => $t('sk'), 'en' => $t('en')];
        }
        return $von;
    }
}

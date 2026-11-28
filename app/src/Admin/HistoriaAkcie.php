<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Obsah\Historia;
use Cergovrun\Obsah\Zverejnenie;
use Cergovrun\Zalohy\Zalohy;
use DomainException;
use Throwable;

/**
 * Akcie História zmien a Zálohy (krok 9). Metódu, CSRF a oprávnenie overí Aplikacia::spracuj pred zavolaním:
 * história a Vrátiť = admin (Rozhodnutia Petra: „admin vidí históriu a môže vrátiť“), zálohy = admin,
 * stiahnutie zálohy = hlavný admin (v zálohe sú aj účty, hashe hesiel a šifrované tokeny Výziev).
 */
final class HistoriaAkcie
{
    /** akcia => [metódy, oprávnenie]; Aplikacia ich pridá do svojej tabuľky. */
    public const AKCIE = [
        'historia' => [['GET'], 'historia'],
        'historia_detail' => [['GET'], 'historia'],
        'historia_vrat' => [['POST'], 'historia'],
        'zalohy' => [['GET'], 'zalohy'],
        'zaloha_vytvor' => [['POST'], 'zalohy'],
        'zaloha_stiahnut' => [['GET'], 'zalohy_stiahnut'],
    ];

    public function __construct(
        private readonly Historia $historia,
        private readonly Zverejnenie $zverejnenie,
        private readonly Relacia $relacia,
        private readonly string $cesta,
        private readonly ?Zalohy $zalohy = null,
        private readonly int $zalohyDni = 30,
    ) {
    }

    /** @param array<string, mixed> $ja */
    public function spracuj(string $akcia, Poziadavka $p, array $ja): Odpoved
    {
        if (str_starts_with($akcia, 'zaloh') && $this->zalohy === null) {
            return $this->stranka('Zálohy', Sablony::sprava('Zálohy nie sú nastavené (config: zaloha_priecinok).', true), $ja, 'zalohy', 503);
        }
        return match ($akcia) {
            'historia' => $this->zoznam($p, $ja),
            'historia_detail' => $this->detail($p, $ja),
            'historia_vrat' => $this->vrat($p, $ja),
            'zalohy' => $this->zoznamZaloh($ja),
            'zaloha_vytvor' => $this->vytvorZalohu(),
            'zaloha_stiahnut' => $this->stiahni($p, $ja),
        };
    }

    /** @param array<string, mixed> $ja */
    private function zoznam(Poziadavka $p, array $ja): Odpoved
    {
        $polozka = self::cislo($p->get('polozka'));
        $typ = isset(Historia::TYPY[$p->get('typ')]) ? $p->get('typ') : '';
        $obsah = Sablony::flash($this->relacia->vezmiSpravu())
            . SablonyHistoria::zoznam($this->cesta, $this->relacia->csrfToken(), $this->historia->zoznam($polozka, $typ), $polozka, $typ);
        return $this->stranka('História zmien', $obsah, $ja, 'historia');
    }

    /** @param array<string, mixed> $ja */
    private function detail(Poziadavka $p, array $ja): Odpoved
    {
        $hid = self::cislo($p->get('id'));
        $z = $hid === null ? null : $this->historia->najdi($hid);
        if ($z === null) {
            return $this->neexistuje($ja);
        }
        return $this->stranka('Zmena: ' . $z['nazov'], Sablony::flash($this->relacia->vezmiSpravu())
            . SablonyHistoria::detail($this->cesta, $this->relacia->csrfToken(), $z), $ja, 'historia');
    }

    /**
     * Vrátiť: obnoví stav pred zmenou ako novú zmenu. Ak je položka teraz alebo po vrátení zverejnená, beží v transakcii
     * zverejnenia (DB aj web sa zmenia spolu, pri chybe ani jedno). Verzia z formulára chráni pred súbežnou úpravou.
     * @param array<string, mixed> $ja
     */
    private function vrat(Poziadavka $p, array $ja): Odpoved
    {
        $hid = self::cislo($p->post('id'));
        $stavy = $hid === null ? null : $this->historia->stavy($hid);
        if ($stavy === null) {
            return $this->neexistuje($ja);
        }
        $verzia = (int) $p->post('verzia');
        $kto = (int) $ja['id'];
        $vysledok = null;
        $zmena = function () use ($hid, $verzia, $kto, &$vysledok): void {
            $vysledok = $this->historia->vrat($hid, $verzia, $kto);
        };
        try {
            if (in_array('zverejnene', $stavy, true)) {
                $this->zverejnenie->zverejni($zmena);
            } else {
                $zmena();
            }
        } catch (DomainException $e) {
            return $this->stranka('Vrátenie sa neurobilo', Sablony::sprava($e->getMessage(), true)
                . '<p><a href="' . Sablony::e($this->cesta) . '?a=historia">Späť na históriu</a></p>', $ja, 'historia', 409);
        } catch (Throwable $e) {
            error_log('Administrácia Čergovrun (história): ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
            $this->relacia->nastavSpravu('!Vrátenie zlyhalo, v databáze ani na webe sa nič nezmenilo. Skúste to znova alebo kontaktujte správcu.');
            return Odpoved::presmeruj($this->cesta . '?a=historia');
        }
        $this->relacia->nastavSpravu(in_array('zverejnene', $stavy, true)
            ? 'Predchádzajúci stav je obnovený a web je znova zverejnený.'
            : 'Predchádzajúci stav je obnovený (koncept, na webe sa nič nemení).');
        return Odpoved::presmeruj($this->cesta . '?a=historia&polozka=' . (int) ($vysledok['id'] ?? 0));
    }

    /** @param array<string, mixed> $ja */
    private function zoznamZaloh(array $ja): Odpoved
    {
        $obsah = Sablony::flash($this->relacia->vezmiSpravu()) . SablonyHistoria::zalohy($this->cesta, $this->relacia->csrfToken(),
            $this->zalohy->zoznam(), Roly::smie((string) $ja['rola'], 'zalohy_stiahnut'), $this->zalohyDni);
        return $this->stranka('Zálohy', $obsah, $ja, 'zalohy');
    }

    private function vytvorZalohu(): Odpoved
    {
        try {
            $z = $this->zalohy->vytvor();
            $this->relacia->nastavSpravu('Záloha je hotová (' . $z['media'] . ' súborov médií).');
        } catch (Throwable $e) {
            error_log('Administrácia Čergovrun (záloha): ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
            $this->relacia->nastavSpravu('!Zálohu sa nepodarilo vytvoriť. Kontaktujte správcu.');
        }
        return Odpoved::presmeruj($this->cesta . '?a=zalohy');
    }

    /** @param array<string, mixed> $ja */
    private function stiahni(Poziadavka $p, array $ja): Odpoved
    {
        $meno = $p->get('f');
        $subor = $this->zalohy->cesta($meno);
        if ($subor === null) {
            return $this->stranka('Záloha neexistuje', '<p><a href="' . Sablony::e($this->cesta) . '?a=zalohy">Späť na zálohy</a></p>', $ja, 'zalohy', 404);
        }
        $o = new Odpoved(200, '', [
            'Content-Type' => 'application/x-tar',
            'Content-Disposition' => 'attachment; filename="' . $meno . '"',
            'Content-Length' => (string) filesize($subor),
        ]);
        $o->subor = $subor;
        return $o;
    }

    /** @param array<string, mixed> $ja */
    private function neexistuje(array $ja): Odpoved
    {
        return $this->stranka('Záznam neexistuje', '<p><a href="' . Sablony::e($this->cesta) . '?a=historia">Späť na históriu</a></p>', $ja, 'historia', 404);
    }

    private static function cislo(string $s): ?int
    {
        $c = filter_var($s, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $c === false ? null : $c;
    }

    /** @param array<string, mixed> $ja */
    private function stranka(string $titul, string $obsah, array $ja, string $sekcia, int $status = 200): Odpoved
    {
        return new Odpoved($status, Sablony::stranka($titul, $obsah, $this->cesta, $this->relacia->csrfToken(), $ja, $sekcia));
    }
}

<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Closure;
use DateTimeImmutable;

/**
 * Údaje relácie nad poľom (na webe $_SESSION, v testoch obyčajné pole) a CSRF token.
 * Po 30 min nečinnosti sa používateľ odhlási. Pri prihlásení a odhlásení sa mení ID relácie aj CSRF token.
 * Rolu ani zablokovanie relácia nedrží: Aplikacia pri každej požiadavke načíta používateľa z DB
 * a porovná relacia_verzia (zmena hesla, roly, zablokovanie = odhlásenie).
 */
final class Relacia
{
    public const NECINNOST_S = 1800;

    /** @var array<string, mixed> */
    private array $data;

    /**
     * @param array<string, mixed> $data
     * @param Closure(): void $regenerujId
     * @param Closure(): DateTimeImmutable $teraz
     */
    public function __construct(array &$data, private Closure $regenerujId, private Closure $teraz)
    {
        $this->data = &$data;
    }

    /** @param array<string, mixed> $pouzivatel riadok z adm_pouzivatelia */
    public function prihlas(array $pouzivatel): void
    {
        ($this->regenerujId)();
        $this->data = [
            'pouzivatel_id' => (int) $pouzivatel['id'],
            'verzia' => (int) $pouzivatel['relacia_verzia'],
            'aktivita' => ($this->teraz)()->getTimestamp(),
            'csrf' => bin2hex(random_bytes(32)),
        ];
    }

    public function odhlas(): void
    {
        $sprava = $this->data['sprava'] ?? null;
        $this->data = [];
        ($this->regenerujId)();
        if ($sprava !== null) {
            $this->data['sprava'] = $sprava;
        }
    }

    /**
     * Prihlásený používateľ (id a verzia) alebo null. Po nečinnosti odhlási, inak posunie čas aktivity.
     * @return array{id:int, verzia:int}|null
     */
    public function prihlaseny(): ?array
    {
        if (!isset($this->data['pouzivatel_id'], $this->data['aktivita'])) {
            return null;
        }
        $teraz = ($this->teraz)()->getTimestamp();
        if ($teraz - (int) $this->data['aktivita'] > self::NECINNOST_S) {
            $this->odhlas();
            $this->data['sprava'] = 'Boli ste odhlásený po 30 minútach nečinnosti.';
            return null;
        }
        $this->data['aktivita'] = $teraz;
        return ['id' => (int) $this->data['pouzivatel_id'], 'verzia' => (int) $this->data['verzia']];
    }

    public function csrfToken(): string
    {
        if (!isset($this->data['csrf']) || !is_string($this->data['csrf'])) {
            $this->data['csrf'] = bin2hex(random_bytes(32));
        }
        return $this->data['csrf'];
    }

    public function overCsrf(mixed $token): bool
    {
        return is_string($token) && isset($this->data['csrf']) && is_string($this->data['csrf'])
            && hash_equals($this->data['csrf'], $token);
    }

    /** Jednorazová správa pre ďalšiu stránku (po presmerovaní). */
    public function nastavSpravu(string $sprava): void
    {
        $this->data['sprava'] = $sprava;
    }

    /** Náhľady konceptov, ktoré smie táto relácia otvoriť (posledných 10). */
    public function pridajNahlad(string $id): void
    {
        $zoznam = is_array($this->data['nahlady'] ?? null) ? $this->data['nahlady'] : [];
        $zoznam[] = $id;
        $this->data['nahlady'] = array_slice($zoznam, -10);
    }

    public function smieNahlad(string $id): bool
    {
        return is_array($this->data['nahlady'] ?? null) && in_array($id, $this->data['nahlady'], true);
    }

    public function vezmiSpravu(): ?string
    {
        $s = $this->data['sprava'] ?? null;
        unset($this->data['sprava']);
        return is_string($s) ? $s : null;
    }
}

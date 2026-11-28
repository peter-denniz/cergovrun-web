<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Overenie e-mailu a hesla s blokovaním podľa e-mailu aj IP odtlačku.
 * Blokovanie sa kontroluje pred overením hesla: počas neho neprejde ani správne heslo.
 * Neexistujúci e-mail, zlé heslo aj neaktivovaný účet (bez hesla) dávajú rovnakú odpoveď ZLE.
 */
final class Prihlasenie
{
    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(
        private Pouzivatelia $pouzivatelia,
        private Blokovanie $blokovanie,
        private string $ipKluc,
        private Closure $teraz,
    ) {
        if (strlen($ipKluc) < 32) {
            throw new InvalidArgumentException('Kľúč IP odtlačku (admin_hmac_kluc) musí mať aspoň 32 znakov');
        }
    }

    public static function klucEmailu(string $email): string
    {
        return hash('sha256', 'email:' . Pouzivatelia::normalizujEmail($email));
    }

    public function klucIp(string $ip): string
    {
        return hash_hmac('sha256', 'ip:' . $ip, $this->ipKluc);
    }

    /** Po nastavení nového hesla z odkazu v e-maile (IP blokovanie ostáva). */
    public function odblokujEmail(string $email): void
    {
        $this->blokovanie->vynuluj('email', self::klucEmailu($email));
    }

    public function prihlas(string $email, string $heslo, string $ip): VysledokPrihlasenia
    {
        $kE = self::klucEmailu($email);
        $kIp = $this->klucIp($ip);
        $bE = $this->blokovanie->blokovaneDo('email', $kE);
        $bIp = $this->blokovanie->blokovaneDo('ip', $kIp);
        if ($bE !== null || $bIp !== null) {
            $do = $bE === null ? $bIp : ($bIp === null ? $bE : max($bE, $bIp));
            return new VysledokPrihlasenia(StavPrihlasenia::Blokovane, null, $do);
        }

        $p = $email === '' ? null : $this->pouzivatelia->najdiPodlaEmailu($email);
        $hash = $p['heslo_hash'] ?? null;
        // Overiť vždy (aj neznámy e-mail ide cez falošný hash), aby čas odpovede neprezradil existenciu účtu.
        $spravne = Hesla::over($heslo, $hash);
        if ($p === null || !$spravne) {
            $this->blokovanie->zlyPokus('email', $kE);
            $this->blokovanie->zlyPokus('ip', $kIp);
            return new VysledokPrihlasenia(StavPrihlasenia::Zle);
        }
        if ((int) $p['zablokovany'] === 1) {
            return new VysledokPrihlasenia(StavPrihlasenia::ZablokovanyUcet);
        }

        $this->blokovanie->vynuluj('email', $kE);
        $novy = Hesla::potrebujeNovy($hash) ? Hesla::hash($heslo) : null;
        $this->pouzivatelia->zapisPrihlasenie((int) $p['id'], Cas::sql(($this->teraz)()), $novy);
        return new VysledokPrihlasenia(StavPrihlasenia::Ok, $this->pouzivatelia->najdi((int) $p['id']));
    }
}

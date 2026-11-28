<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Tokeny pozvánok a obnovy hesla (adm_tokeny). Token je 64 hex znakov z random_bytes(32),
 * v DB je len jeho SHA-256. Platí 1 h, použiť sa dá raz. Nový token toho istého typu zruší staré nepoužité.
 * over() token nespotrebuje (GET formulára; skenery pošty otvárajú odkazy), pouzi() ho spotrebuje atomicky (POST).
 */
final class Tokeny
{
    public const PLATNOST_S = 3600;
    public const TYPY = ['pozvanka', 'obnova'];

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(private PDO $db, private Closure $teraz)
    {
    }

    public function vydaj(int $pouzivatelId, string $typ): string
    {
        self::overTyp($typ);
        $teraz = ($this->teraz)();
        $token = bin2hex(random_bytes(32));
        $this->db->prepare('DELETE FROM adm_tokeny WHERE pouzivatel_id = ? AND typ = ? AND pouzity IS NULL')
            ->execute([$pouzivatelId, $typ]);
        $this->db->prepare('INSERT INTO adm_tokeny (pouzivatel_id, typ, token_hash, vytvorene, plati_do) VALUES (?, ?, ?, ?, ?)')
            ->execute([
                $pouzivatelId, $typ, hash('sha256', $token), Cas::sql($teraz),
                Cas::sql($teraz->modify('+' . self::PLATNOST_S . ' seconds')),
            ]);
        return $token;
    }

    /** Id používateľa, ak je token platný (nespotrebuje ho). */
    public function over(string $token, string $typ): ?int
    {
        self::overTyp($typ);
        if (!self::maTvar($token)) {
            return null;
        }
        $q = $this->db->prepare('SELECT pouzivatel_id FROM adm_tokeny WHERE token_hash = ? AND typ = ?'
            . ' AND pouzity IS NULL AND plati_do > ?');
        $q->execute([hash('sha256', $token), $typ, Cas::sql(($this->teraz)())]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** Spotrebuje token a vráti id používateľa; pri neplatnom, použitom alebo prepadnutom null. */
    public function pouzi(string $token, string $typ): ?int
    {
        self::overTyp($typ);
        if (!self::maTvar($token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $teraz = Cas::sql(($this->teraz)());
        $u = $this->db->prepare('UPDATE adm_tokeny SET pouzity = ? WHERE token_hash = ? AND typ = ?'
            . ' AND pouzity IS NULL AND plati_do > ?');
        $u->execute([$teraz, $hash, $typ, $teraz]);
        if ($u->rowCount() !== 1) {
            return null;
        }
        $q = $this->db->prepare('SELECT pouzivatel_id FROM adm_tokeny WHERE token_hash = ?');
        $q->execute([$hash]);
        return (int) $q->fetchColumn();
    }

    /** Kedy bol vydaný posledný nepoužitý token (obmedzenie opakovaného posielania e-mailov). */
    public function poslednyVydany(int $pouzivatelId, string $typ): ?DateTimeImmutable
    {
        self::overTyp($typ);
        $q = $this->db->prepare('SELECT MAX(vytvorene) FROM adm_tokeny WHERE pouzivatel_id = ? AND typ = ? AND pouzity IS NULL');
        $q->execute([$pouzivatelId, $typ]);
        $v = $q->fetchColumn();
        return $v === null || $v === false ? null : Cas::zoSql((string) $v);
    }

    public function zrus(int $pouzivatelId): void
    {
        $this->db->prepare('DELETE FROM adm_tokeny WHERE pouzivatel_id = ? AND pouzity IS NULL')->execute([$pouzivatelId]);
    }

    private static function maTvar(string $token): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $token) === 1;
    }

    private static function overTyp(string $typ): void
    {
        if (!in_array($typ, self::TYPY, true)) {
            throw new InvalidArgumentException("Neznámy typ tokenu: {$typ}");
        }
    }
}

<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use DomainException;
use PDO;
use PDOException;

/**
 * Tabuľka adm_pouzivatelia. Riadok je pole s kľúčmi stĺpcov (id, email, meno, heslo_hash, rola, zablokovany,
 * relacia_verzia, …). Zmena hesla, roly alebo zablokovania zvýši relacia_verzia (odhlási staré relácie).
 */
final class Pouzivatelia
{
    public function __construct(private PDO $db)
    {
    }

    public static function normalizujEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** @return array<string, mixed>|null */
    public function najdi(int $id): ?array
    {
        $q = $this->db->prepare('SELECT * FROM adm_pouzivatelia WHERE id = ?');
        $q->execute([$id]);
        $r = $q->fetch();
        return $r === false ? null : $r;
    }

    /** @return array<string, mixed>|null */
    public function najdiPodlaEmailu(string $email): ?array
    {
        $q = $this->db->prepare('SELECT * FROM adm_pouzivatelia WHERE email = ?');
        $q->execute([self::normalizujEmail($email)]);
        $r = $q->fetch();
        return $r === false ? null : $r;
    }

    /** @return list<array<string, mixed>> */
    public function zoznam(): array
    {
        return $this->db->query('SELECT id, email, meno, rola, zablokovany, heslo_hash IS NOT NULL AS aktivny,'
            . ' posledne_prihlasenie FROM adm_pouzivatelia ORDER BY email')->fetchAll();
    }

    /** Nový používateľ bez hesla (heslo si nastaví z pozvánky alebo ho dá CLI). Vráti id. */
    public function vytvor(string $email, string $meno, string $rola, ?string $hesloHash = null): int
    {
        $email = self::normalizujEmail($email);
        $meno = trim($meno);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            throw new DomainException('Neplatný e-mail.');
        }
        if (!Roly::jePlatna($rola)) {
            throw new DomainException('Neplatná rola.');
        }
        if (mb_strlen($meno) > 80) {
            throw new DomainException('Meno môže mať najviac 80 znakov.');
        }
        try {
            $this->db->prepare('INSERT INTO adm_pouzivatelia (email, meno, heslo_hash, rola) VALUES (?, ?, ?, ?)')
                ->execute([$email, $meno, $hesloHash, $rola]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new DomainException('Používateľ s týmto e-mailom už existuje.');
            }
            throw $e;
        }
        return (int) $this->db->lastInsertId();
    }

    public function nastavHeslo(int $id, string $hesloHash): void
    {
        $this->db->prepare('UPDATE adm_pouzivatelia SET heslo_hash = ?, relacia_verzia = relacia_verzia + 1 WHERE id = ?')
            ->execute([$hesloHash, $id]);
    }

    /** Po úspešnom prihlásení; nový hash, ak treba prehashovať (iný algoritmus alebo cena). */
    public function zapisPrihlasenie(int $id, string $kedy, ?string $novyHash = null): void
    {
        if ($novyHash !== null) {
            $this->db->prepare('UPDATE adm_pouzivatelia SET posledne_prihlasenie = ?, heslo_hash = ? WHERE id = ?')
                ->execute([$kedy, $novyHash, $id]);
            return;
        }
        $this->db->prepare('UPDATE adm_pouzivatelia SET posledne_prihlasenie = ? WHERE id = ?')->execute([$kedy, $id]);
    }

    public function zmenRolu(int $id, string $rola): void
    {
        if (!Roly::jePlatna($rola)) {
            throw new DomainException('Neplatná rola.');
        }
        $this->db->prepare('UPDATE adm_pouzivatelia SET rola = ?, relacia_verzia = relacia_verzia + 1 WHERE id = ?')
            ->execute([$rola, $id]);
    }

    public function nastavZablokovanie(int $id, bool $zablokovany): void
    {
        $this->db->prepare('UPDATE adm_pouzivatelia SET zablokovany = ?, relacia_verzia = relacia_verzia + 1 WHERE id = ?')
            ->execute([$zablokovany ? 1 : 0, $id]);
    }

    /** Hlavní admini, ktorí sa môžu prihlásiť (majú heslo a nie sú zablokovaní). */
    public function pocetAktivnychHlavnych(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM adm_pouzivatelia WHERE rola = 'hlavny_admin'"
            . ' AND zablokovany = 0 AND heslo_hash IS NOT NULL')->fetchColumn();
    }
}

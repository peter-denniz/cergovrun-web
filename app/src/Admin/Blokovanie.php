<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Closure;
use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * Blokovanie prihlásenia (tabuľka adm_prihlasenia): 5 zlých pokusov do 15 minút = blokovanie na 15 minút.
 * Počíta sa zvlášť pre e-mail a pre IP odtlačok. Počas blokovania sa pokusy nepočítajú (blokovanie sa nepredlžuje).
 */
final class Blokovanie
{
    public const LIMIT = 5;
    public const OKNO_S = 900;
    public const BLOK_S = 900;
    /** Riadky bez blokovania staršie ako deň sa pri zápise zmažú. */
    private const UPRATAT_PO_S = 86400;

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(private PDO $db, private Closure $teraz)
    {
    }

    /** Do kedy je kľúč zablokovaný, alebo null. */
    public function blokovaneDo(string $typ, string $kluc): ?DateTimeImmutable
    {
        $q = $this->db->prepare('SELECT blokovane_do FROM adm_prihlasenia WHERE typ = ? AND kluc = ? AND blokovane_do > ?');
        $q->execute([$typ, $kluc, Cas::sql(($this->teraz)())]);
        $do = $q->fetchColumn();
        return $do === false || $do === null ? null : Cas::zoSql((string) $do);
    }

    public function zlyPokus(string $typ, string $kluc): void
    {
        $teraz = ($this->teraz)();
        $sTeraz = Cas::sql($teraz);
        $this->db->prepare('DELETE FROM adm_prihlasenia WHERE zmenene < ? AND (blokovane_do IS NULL OR blokovane_do < ?)')
            ->execute([Cas::sql($teraz->modify('-' . self::UPRATAT_PO_S . ' seconds')), $sTeraz]);

        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO adm_prihlasenia (typ, kluc, zle_pokusy, zmenene) VALUES (?, ?, 0, ?)'
                . ' ON DUPLICATE KEY UPDATE kluc = kluc')->execute([$typ, $kluc, $sTeraz]);
            $q = $this->db->prepare('SELECT zle_pokusy, prvy_zly, blokovane_do FROM adm_prihlasenia'
                . ' WHERE typ = ? AND kluc = ? FOR UPDATE');
            $q->execute([$typ, $kluc]);
            $r = $q->fetch();

            if ($r['blokovane_do'] !== null && Cas::zoSql($r['blokovane_do']) > $teraz) {
                $this->db->commit();
                return;
            }
            $zaciatokOkna = $teraz->modify('-' . self::OKNO_S . ' seconds');
            if ($r['prvy_zly'] === null || Cas::zoSql($r['prvy_zly']) <= $zaciatokOkna) {
                $pokusy = 1;
                $prvy = $sTeraz;
            } else {
                $pokusy = (int) $r['zle_pokusy'] + 1;
                $prvy = $r['prvy_zly'];
            }
            $blokDo = null;
            if ($pokusy >= self::LIMIT) {
                $blokDo = Cas::sql($teraz->modify('+' . self::BLOK_S . ' seconds'));
                $pokusy = 0;
                $prvy = null;
            }
            $this->db->prepare('UPDATE adm_prihlasenia SET zle_pokusy = ?, prvy_zly = ?, blokovane_do = ?, zmenene = ?'
                . ' WHERE typ = ? AND kluc = ?')->execute([$pokusy, $prvy, $blokDo, $sTeraz, $typ, $kluc]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function vynuluj(string $typ, string $kluc): void
    {
        $this->db->prepare('DELETE FROM adm_prihlasenia WHERE typ = ? AND kluc = ?')->execute([$typ, $kluc]);
    }
}

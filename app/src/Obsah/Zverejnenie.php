<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Cergovrun\Generator\Generator;
use Cergovrun\Generator\Subory;
use Cergovrun\Media\Kniznica;
use Closure;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Zverejnenie webov z DB a náhľad konceptu (krok 5).
 *
 * zverejni(): v jednej DB transakcii urobí zmenu stavu (closure), exportuje zverejnený obsah do dočasného priečinka
 * (rovnaké spojenie vidí ešte nepotvrdenú zmenu), vygeneruje weby cez Generator::zverejni() do cieľa a až potom
 * transakciu potvrdí. Pri chybe sa vráti DB aj cieľ (Generator mení cieľ až po úspešnom zostavení).
 * Súbežné zverejnenia sa vylučujú zámkom GET_LOCK.
 *
 * nahlad(): rovnaký obsah + pracovná verzia jedného článku, zostavené do $nahladCiel/<id>/ s adresami webov,
 * ktoré ukazujú do náhľadu (odkazy medzi webmi ostanú v náhľade). Nič sa nezverejní.
 *
 * Cieľ zverejnenia aj náhľadu musí byť mimo repa alebo v dist/ (ako generuj.php), lebo Generator maže priečinky webov.
 */
final class Zverejnenie
{
    public const ZAMOK = 'cergovrun_zverejnenie';
    /** Náhľady staršie ako toto sa pri ďalšom náhľade zmažú. */
    public const NAHLAD_PLATNOST_S = 3600;

    /**
     * @param string $zdroj koreň repa (šablóny, spolocne/, galeria/, weby.json)
     * @param array<string, string> $adresy prepis adries webov pri zverejnení [kľúč webu => adresa] (lokálny test)
     */
    public function __construct(
        private readonly PDO $db,
        private readonly string $zdroj,
        private readonly string $ciel,
        private readonly string $nahladCiel,
        private readonly array $adresy = [],
        private readonly ?Kniznica $media = null,
    ) {
        self::overCiel($zdroj, $ciel);
        self::overCiel($zdroj, $nahladCiel);
        if (self::kanonicka($ciel) === self::kanonicka($nahladCiel)) {
            throw new RuntimeException('Náhľad a zverejnenie musia mať rôzne priečinky');
        }
        if ($media !== null) {
            // úložisko médií nesmie byť v repe ani v priečinku, ktorý generátor maže
            self::overCiel($zdroj, $media->ulozisko());
            $m = self::kanonicka($media->ulozisko());
            foreach ([$ciel, $nahladCiel] as $c) {
                $c = self::kanonicka($c);
                if ($m === $c || str_starts_with($m, $c . '/') || str_starts_with($c, $m . '/')) {
                    throw new RuntimeException('Úložisko médií musí byť mimo cieľa zverejnenia aj náhľadu');
                }
            }
        }
    }

    /**
     * @param (Closure(): void)|null $zmena zmena v DB, ktorá sa potvrdí len spolu s úspešným vygenerovaním
     * @return array<string, string> [kľúč webu => priečinok]
     */
    public function zverejni(?Closure $zmena = null): array
    {
        $this->zamkni();
        $data = $this->docasny('data');
        try {
            $this->db->beginTransaction();
            if ($zmena !== null) {
                $zmena();
            }
            $this->exportuj($data, []);
            $weby = $this->weby();
            foreach ($this->adresy as $web => $adresa) {
                if (isset($weby[$web])) {
                    $weby[$web]['adresa'] = $adresa;
                }
            }
            $vysledok = (new Generator($this->zdroj, $data))->zverejni($this->ciel, weby: $weby, navyse: $this->mediaNaWeb());
            $this->db->commit();
            return $vysledok;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        } finally {
            Subory::zmaz($data);
            $this->odomkni();
        }
    }

    /**
     * Zostaví náhľad s pracovnou verziou položky $id. Vráti id náhľadu (32 hex), súbory sú v priecinokNahladu().
     * @param string $adresaNahladu absolútna adresa, pod ktorou sa náhľad zobrazí: <adresa><id>/<priečinok webu>/
     * @param array<int, string> $dalsie [id => pracovný text] ďalších položiek, ktoré patria k článku (vlastná trať preteku)
     */
    public function nahlad(int $id, string $pracovna, string $adresaNahladu, ?string $pracovnaEn = null, array $dalsie = []): string
    {
        $this->upratNahlady();
        $pid = bin2hex(random_bytes(16));
        $data = $this->docasny('nahlad-data');
        try {
            $this->exportuj($data, [$id => $pracovna] + $dalsie, $pracovnaEn === null ? [] : [$id => $pracovnaEn]);
            $generator = new Generator($this->zdroj, $data);
            $stranky = $generator->stranky();
            $weby = $this->weby();
            foreach ($weby as $web => $v) {
                $priecinok = (string) ($stranky[$web]['priecinok'] ?? $web);
                $weby[$web]['adresa'] = rtrim($adresaNahladu, '/') . '/' . $pid . '/' . $priecinok . '/';
            }
            $hotove = $generator->zostav($this->priecinokNahladu($pid), false, $weby);
            foreach ($this->mediaNaWeb() as $web => $subory) {
                if (isset($hotove[$web])) {
                    Generator::pridajSubory($hotove[$web], $subory);
                }
            }
        } catch (Throwable $e) {
            Subory::zmaz($this->priecinokNahladu($pid));
            throw $e;
        } finally {
            Subory::zmaz($data);
        }
        return $pid;
    }

    public function priecinokNahladu(string $pid): string
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $pid)) {
            throw new RuntimeException('Neplatné id náhľadu');
        }
        return rtrim($this->nahladCiel, '\\/') . '/' . $pid;
    }

    /**
     * Priečinok webu v náhľade alebo v zverejnenom cieli podľa stranky.json (napr. klub → cergovrun.sk); pretek pridaný
     * v administrácii je v priečinku klubu (cergovrun.sk/<slug>).
     */
    public function priecinokWebu(string $web): string
    {
        return (string) ((new Generator($this->zdroj))->konfiguraciaWebu($web)['priecinok'] ?? $web);
    }

    /** Adresa zverejneného webu (s prepisom adries lokálneho testu); pretek pridaný v administrácii = adresa klubu + <slug>/. */
    public function adresaWebu(string $web): string
    {
        $weby = $this->weby();
        foreach ($this->adresy as $w => $a) {
            if (isset($weby[$w])) {
                $weby[$w]['adresa'] = $a;
            }
        }
        return isset($weby[$web]) ? (string) ($weby[$web]['adresa'] ?? '') : (string) ($weby['klub']['adresa'] ?? '') . $web . '/';
    }

    /**
     * Médiá z knižnice idú do webu klubu (media/…), lebo cergovrun.sk/media/ používajú všetky weby.
     * @return array<string, array<string, string>>
     */
    private function mediaNaWeb(): array
    {
        return $this->media === null ? [] : ['klub' => $this->media->suboryNaWeb()];
    }

    /**
     * @param array<int, string> $navyse
     * @param array<int, string> $navyseEn
     */
    private function exportuj(string $priecinok, array $navyse, array $navyseEn = []): void
    {
        $vysledok = (new Export($this->db))->spusti($priecinok, false, $navyse, $navyseEn);
        $chyba = array_keys(array_filter($vysledok, static fn (?int $n): bool => $n === null));
        if ($chyba !== []) {
            throw new RuntimeException('V databáze chýba obsah pre ' . implode(', ', $chyba)
                . ' (najprv treba importovať data/*.json: app/importuj.php)');
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function weby(): array
    {
        return (new Generator($this->zdroj))->weby();
    }

    private function upratNahlady(): void
    {
        if (!is_dir($this->nahladCiel)) {
            return;
        }
        $hranica = time() - self::NAHLAD_PLATNOST_S;
        foreach (scandir($this->nahladCiel) ?: [] as $meno) {
            $cesta = $this->nahladCiel . '/' . $meno;
            if (preg_match('/^[0-9a-f]{32}$/D', $meno) && is_dir($cesta) && filemtime($cesta) < $hranica) {
                Subory::zmaz($cesta);
            }
        }
    }

    private function docasny(string $druh): string
    {
        return sys_get_temp_dir() . '/cergovrun-' . $druh . '-' . bin2hex(random_bytes(6));
    }

    private function zamkni(): void
    {
        $q = $this->db->prepare('SELECT GET_LOCK(?, 30)');
        $q->execute([self::ZAMOK]);
        if ((int) $q->fetchColumn() !== 1) {
            throw new RuntimeException('Práve prebieha iné zverejnenie, skúste to o chvíľu.');
        }
    }

    private function odomkni(): void
    {
        $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([self::ZAMOK]);
    }

    /** Cieľ mimo repa alebo v dist/ (pravidlo z generuj.php). */
    public static function overCiel(string $zdroj, string $ciel): void
    {
        if (trim($ciel) === '') {
            throw new RuntimeException('Cieľ zverejnenia nie je nastavený (config: zverejnenie_ciel)');
        }
        $repo = self::kanonicka($zdroj);
        $c = self::kanonicka($ciel);
        if (($c === $repo || str_starts_with($c, $repo . '/')) && !str_starts_with($c, $repo . '/dist/')) {
            throw new RuntimeException('Cieľ zverejnenia a náhľadu musí byť mimo repa alebo v dist/<priečinok>');
        }
    }

    /** Absolútna cesta s / a malými písmenami; neexistujúca časť sa pripojí k najbližšiemu existujúcemu rodičovi. */
    private static function kanonicka(string $p): string
    {
        $p = rtrim(str_replace('\\', '/', $p), '/');
        $existujuci = $p;
        $zvysok = '';
        while (!file_exists($existujuci) && dirname($existujuci) !== $existujuci) {
            $zvysok = '/' . basename($existujuci) . $zvysok;
            $existujuci = dirname($existujuci);
        }
        return strtolower(rtrim(str_replace('\\', '/', (string) (realpath($existujuci) ?: $existujuci)), '/') . $zvysok);
    }
}

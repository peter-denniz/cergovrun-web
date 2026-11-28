<?php
declare(strict_types=1);

// Generátor webov v PHP (prepis nastroje/zostav.py). Len z príkazového riadku:
//   php app/generuj.php cielovy-priecinok [--nahlad] [--adresy weby.netlify.json] [--spoj] [--z-db]
// --nahlad  adresy http://localhost:<port>/ (ako zostav.py --nahlad)
// --adresy  iný súbor s adresami namiesto weby.json (relatívne ku koreňu repa)
// --spoj    weby na jednej doméne spojí do cieľ/<doména>/
// --z-db    obsah data/ sa vezme z DB (zverejnené položky, Obsah\Export), inak z data/ repa
// Cieľ musí byť mimo repa alebo v dist/ (v .gitignore). Každý web sa vymení premenovaním z dočasného priečinka.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use Cergovrun\Db;
use Cergovrun\Generator\Generator;
use Cergovrun\Generator\Subory;
use Cergovrun\Konfig;
use Cergovrun\Obsah\Export;

$pouzitie = "Použitie: php app/generuj.php cielovy-priecinok [--nahlad] [--adresy subor.json] [--spoj] [--z-db]\n";
$argumenty = array_slice($argv, 1);
$nahlad = $spoj = $zDb = false;
$adresy = null;
$ciel = null;
for ($i = 0; $i < count($argumenty); $i++) {
    $a = $argumenty[$i];
    if ($a === '--nahlad') {
        $nahlad = true;
    } elseif ($a === '--spoj') {
        $spoj = true;
    } elseif ($a === '--z-db') {
        $zDb = true;
    } elseif ($a === '--adresy' && isset($argumenty[$i + 1])) {
        $adresy = $argumenty[++$i];
    } elseif ($ciel === null && !str_starts_with($a, '--')) {
        $ciel = $a;
    } else {
        fwrite(STDERR, $pouzitie);
        exit(2);
    }
}
if ($ciel === null) {
    fwrite(STDERR, $pouzitie);
    exit(2);
}

$koren = dirname(__DIR__);
$data = null;
try {
    // cieľ: mimo repa alebo v dist/ (v .gitignore); nikdy nie koreň repa ani zdrojové priečinky
    $kanonicky = static function (string $p): string {
        $p = str_replace('\\', '/', $p);
        $existujuci = $p;
        $zvysok = '';
        while (!file_exists($existujuci) && dirname($existujuci) !== $existujuci) {
            $zvysok = '/' . basename($existujuci) . $zvysok;
            $existujuci = dirname($existujuci);
        }
        return strtolower(rtrim(str_replace('\\', '/', (string) (realpath($existujuci) ?: $existujuci)), '/') . $zvysok);
    };
    $repo = $kanonicky($koren);
    $c = $kanonicky($ciel);
    if (($c === $repo || str_starts_with($c, $repo . '/')) && !str_starts_with($c, $repo . '/dist/') && $c !== $repo . '/dist') {
        throw new RuntimeException('Cieľ musí byť mimo repa alebo v dist/');
    }

    $generator = null;
    if ($zDb) {
        $data = sys_get_temp_dir() . '/cergovrun-data-' . bin2hex(random_bytes(4));
        (new Export(Db::pripoj(Konfig::nacitaj()['db'])))->spusti($data);
        $generator = new Generator($koren, $data);
    } else {
        $generator = new Generator($koren);
    }
    $weby = null;
    if ($adresy !== null) {
        $subor = preg_match('~^([A-Za-z]:)?[\\\\/]~', $adresy) ? $adresy : $koren . '/' . $adresy;
        $weby = $generator->weby($subor);
    }
    foreach ($generator->zverejni($ciel, $nahlad, $weby, $spoj) as $kluc => $von) {
        echo str_pad((string) $kluc, $spoj ? 30 : 8) . ' ' . $von . "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Chyba: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    if ($data !== null) {
        Subory::zmaz($data);
    }
}

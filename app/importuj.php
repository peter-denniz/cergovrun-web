<?php
declare(strict_types=1);

// Import data/*.json do DB (adm_obsah). Len z príkazového riadku:
//   php app/importuj.php [priecinok-so-zdrojom] [--prepis]
// Predvolený zdroj je data/ v repe (len číta). Ak už v DB je obsah daného typu, import skončí chybou;
// --prepis ho najprv zmaže (stratia sa koncepty a úpravy z administrácie).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use Cergovrun\Db;
use Cergovrun\Konfig;
use Cergovrun\Obsah\Import;

$argumenty = array_slice($argv, 1);
$prepis = in_array('--prepis', $argumenty, true);
$argumenty = array_values(array_filter($argumenty, static fn (string $a): bool => $a !== '--prepis'));
if (count($argumenty) > 1) {
    fwrite(STDERR, "Použitie: php app/importuj.php [priecinok-so-zdrojom] [--prepis]\n");
    exit(2);
}
$zdroj = $argumenty[0] ?? dirname(__DIR__) . '/data';

try {
    $vysledok = (new Import(Db::pripoj(Konfig::nacitaj()['db'])))->spusti($zdroj, $prepis);
    foreach ($vysledok as $subor => $pocet) {
        echo "{$subor}: {$pocet}\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Chyba: ' . $e->getMessage() . "\n");
    exit(1);
}

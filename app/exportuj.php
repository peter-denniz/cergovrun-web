<?php
declare(strict_types=1);

// Export obsahu z DB do súborov v tvare data/*.json. Len z príkazového riadku:
//   php app/exportuj.php cielovy-priecinok [--vsetko]
// Priamo do data/ repa sa nezapisuje (Netlify náhľad sa obnovuje vedome: skopíruj výsledok ručne).
// --vsetko exportuje aj koncepty (predvolene len zverejnené).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use Cergovrun\Db;
use Cergovrun\Konfig;
use Cergovrun\Obsah\Export;

$argumenty = array_slice($argv, 1);
$vsetko = in_array('--vsetko', $argumenty, true);
$argumenty = array_values(array_filter($argumenty, static fn (string $a): bool => $a !== '--vsetko'));
if (count($argumenty) !== 1) {
    fwrite(STDERR, "Použitie: php app/exportuj.php cielovy-priecinok [--vsetko]\n");
    exit(2);
}

try {
    $ciel = $argumenty[0];
    $kanonicky = static fn (string $p): string => strtolower(rtrim(str_replace('\\', '/', (string) (realpath($p) ?: $p)), '/'));
    if ($kanonicky($ciel) === $kanonicky(dirname(__DIR__) . '/data')) {
        throw new RuntimeException('Export priamo do data/ je zakázaný, zvoľ iný priečinok');
    }
    $vysledok = (new Export(Db::pripoj(Konfig::nacitaj()['db'])))->spusti($ciel, $vsetko);
    foreach ($vysledok as $subor => $pocet) {
        echo $subor . ': ' . ($pocet === null ? 'nezapísané (v DB nič nie je)' : $pocet) . "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Chyba: ' . $e->getMessage() . "\n");
    exit(1);
}

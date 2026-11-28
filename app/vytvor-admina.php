<?php
declare(strict_types=1);

// Vytvorí hlavného admina (prvý účet administrácie). Len z príkazového riadku:
//   php app/vytvor-admina.php email@domena.sk "Meno"              (heslo sa opýta; prázdne = vygeneruje sa)
//   php app/vytvor-admina.php email@domena.sk "Meno" --vygeneruj  (vygeneruje heslo a vypíše ho len do konzoly)
// Heslo sa nikdy nezadáva ako argument (ostalo by v histórii príkazov) a nikam sa neukladá.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Db;
use Cergovrun\Konfig;

$argumenty = array_slice($argv, 1);
$vygeneruj = in_array('--vygeneruj', $argumenty, true);
$argumenty = array_values(array_filter($argumenty, static fn (string $a): bool => $a !== '--vygeneruj'));
if (count($argumenty) < 1 || count($argumenty) > 2) {
    fwrite(STDERR, "Použitie: php app/vytvor-admina.php email@domena.sk [\"Meno\"] [--vygeneruj]\n");
    exit(2);
}
[$email, $meno] = [$argumenty[0], $argumenty[1] ?? ''];

try {
    $heslo = '';
    if (!$vygeneruj) {
        fwrite(STDOUT, 'Heslo (aspoň ' . Hesla::MIN_DLZKA . ' znakov, prázdne = vygenerovať): ');
        $heslo = rtrim((string) fgets(STDIN), "\r\n");
        if ($heslo !== '') {
            fwrite(STDOUT, 'Heslo znova: ');
            $znova = rtrim((string) fgets(STDIN), "\r\n");
            $chyba = Hesla::chyba($heslo, $znova);
            if ($chyba !== null) {
                throw new RuntimeException($chyba);
            }
        }
    }
    $vygenerovane = $heslo === '';
    if ($vygenerovane) {
        $heslo = Hesla::vygeneruj();
    }

    $pouzivatelia = new Pouzivatelia(Db::pripoj(Konfig::nacitaj()['db']));
    if ($pouzivatelia->najdiPodlaEmailu($email) !== null) {
        throw new RuntimeException('Používateľ s týmto e-mailom už existuje');
    }
    $id = $pouzivatelia->vytvor($email, $meno, 'hlavny_admin', Hesla::hash($heslo));
    echo "Hlavný admin vytvorený (id {$id}, " . Pouzivatelia::normalizujEmail($email) . ").\n";
    if ($vygenerovane) {
        echo "Vygenerované heslo (zobrazí sa len teraz, ulož si ho): {$heslo}\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Chyba: ' . $e->getMessage() . "\n");
    exit(1);
}

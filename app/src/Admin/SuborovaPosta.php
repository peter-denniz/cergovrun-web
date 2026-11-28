<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use InvalidArgumentException;
use RuntimeException;

/**
 * Lokálna „pošta“: e-maily pripíše do textového súboru (predvolene vyvoj/posta/posta.txt, je v .gitignore).
 * Súbor obsahuje platné odkazy s tokenmi, preto nikdy nepatrí do gitu ani do webrootu.
 */
final class SuborovaPosta implements Posta
{
    public function __construct(private string $subor)
    {
    }

    public static function predvolenySubor(): string
    {
        return dirname(__DIR__, 3) . '/vyvoj/posta/posta.txt';
    }

    public function posli(string $komu, string $predmet, string $text): void
    {
        if (filter_var($komu, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Neplatný príjemca e-mailu');
        }
        $predmet = str_replace(["\r", "\n"], ' ', $predmet);
        $priecinok = dirname($this->subor);
        if (!is_dir($priecinok) && !mkdir($priecinok, 0700, true) && !is_dir($priecinok)) {
            throw new RuntimeException("Nedá sa vytvoriť priečinok pošty {$priecinok}");
        }
        $zaznam = '=== ' . gmdate('Y-m-d H:i:s') . " UTC\nKomu: {$komu}\nPredmet: {$predmet}\n\n{$text}\n\n";
        if (file_put_contents($this->subor, $zaznam, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("Nedá sa zapísať pošta do {$this->subor}");
        }
    }
}

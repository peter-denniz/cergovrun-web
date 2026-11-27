<?php
declare(strict_types=1);

namespace Cergovrun;

use RuntimeException;

/**
 * Načíta config/config.php (mimo webrootu, nikdy v gite).
 * Cestu možno zmeniť premennou prostredia CERGOVRUN_CONFIG.
 */
final class Konfig
{
    /** @return array<string, mixed> */
    public static function nacitaj(?string $cesta = null): array
    {
        $cesta ??= getenv('CERGOVRUN_CONFIG') ?: dirname(__DIR__, 2) . '/config/config.php';
        if (!is_file($cesta)) {
            throw new RuntimeException('Chýba konfigurácia: skopíruj config/config.example.php na config/config.php');
        }
        $konfig = require $cesta;
        if (!is_array($konfig) || !isset($konfig['db']) || !is_array($konfig['db'])) {
            throw new RuntimeException('Konfigurácia musí vrátiť pole s kľúčom db');
        }
        return $konfig;
    }
}

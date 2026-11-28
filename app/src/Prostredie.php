<?php
declare(strict_types=1);

namespace Cergovrun;

use RuntimeException;

/**
 * Kontrola PHP rozšírení pri štarte webového vstupu (admin/index.php, api/vyzvy/index.php).
 * Záložné riešenie nie je: ak rozšírenie chýba, skončí jasnou chybou.
 * CLI migrácie a testy ju nevolajú (lokálne sodium blokuje Smart App Control).
 */
final class Prostredie
{
    /** Rozšírenia, ktoré potrebuje administrácia a API Výziev na serveri. */
    public const WEB = ['pdo_mysql', 'mbstring', 'sodium'];

    /**
     * Administrácia (admin/index.php) sodium nepotrebuje: heslá sú password_hash, odtlačky hash_hmac.
     * Vďaka tomu ide lokálne aj bez php_sodium.dll (blokuje ho Smart App Control). API Výziev ostáva na WEB.
     */
    public const ADMIN = ['pdo_mysql', 'mbstring'];

    /** @param list<string> $rozsirenia */
    public static function over(array $rozsirenia = self::WEB): void
    {
        $chyba = array_values(array_filter($rozsirenia, static fn (string $r): bool => !extension_loaded($r)));
        if ($chyba !== []) {
            throw new RuntimeException(
                'Chýba PHP rozšírenie: ' . implode(', ', $chyba) . ' (zapni ho v nastaveniach PHP na Websuporte)'
            );
        }
    }
}

<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/** Hashovanie hesiel: Argon2id, ak ho PHP má, inak bcrypt. */
final class Hesla
{
    public const MIN_DLZKA = 10;
    public const MAX_DLZKA = 200;

    private static ?string $falosnyHash = null;

    public static function algoritmus(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public static function hash(string $heslo): string
    {
        return password_hash($heslo, self::algoritmus());
    }

    /** Pri neexistujúcom používateľovi overí proti falošnému hashu, aby čas odpovede neprezradil, či e-mail existuje. */
    public static function over(string $heslo, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            self::$falosnyHash ??= self::hash('falosne-heslo-na-vyrovnanie-casu');
            password_verify($heslo, self::$falosnyHash);
            return false;
        }
        return password_verify($heslo, $hash);
    }

    public static function potrebujeNovy(string $hash): bool
    {
        return password_needs_rehash($hash, self::algoritmus());
    }

    /** Chyba nového hesla pre používateľa alebo null, ak je v poriadku. */
    public static function chyba(string $heslo, string $znova): ?string
    {
        if ($heslo !== $znova) {
            return 'Heslá sa nezhodujú.';
        }
        $dlzka = mb_strlen($heslo);
        if ($dlzka < self::MIN_DLZKA) {
            return 'Heslo musí mať aspoň ' . self::MIN_DLZKA . ' znakov.';
        }
        if ($dlzka > self::MAX_DLZKA) {
            return 'Heslo môže mať najviac ' . self::MAX_DLZKA . ' znakov.';
        }
        return null;
    }

    /** Náhodné heslo (CLI pri vytvorení prvého admina): 20 znakov bez zameniteľných (0/O, 1/l/I). */
    public static function vygeneruj(int $dlzka = 20): string
    {
        $znaky = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $heslo = '';
        for ($i = 0; $i < $dlzka; $i++) {
            $heslo .= $znaky[random_int(0, strlen($znaky) - 1)];
        }
        return $heslo;
    }
}

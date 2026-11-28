<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/**
 * Roly a oprávnenia (zadanie, „Kto čo smie“). Kontroluje sa na serveri pri každej akcii (Aplikacia::spracuj).
 * redaktor < admin < hlavny_admin; vyššia rola smie všetko, čo nižšia. Neznáme oprávnenie = zakázané.
 */
final class Roly
{
    /** @var array<string, int> */
    public const UROVEN = ['redaktor' => 1, 'admin' => 2, 'hlavny_admin' => 3];

    /** @var array<string, string> */
    public const NAZOV = ['redaktor' => 'Redaktor', 'admin' => 'Admin', 'hlavny_admin' => 'Hlavný admin'];

    /** Oprávnenie => najnižšia rola, ktorá ho má. Ďalšie kroky sem pridajú svoje akcie. */
    public const OPRAVNENIA = [
        'prehlad' => 'redaktor',
        'novinky' => 'redaktor',
        'fotky' => 'redaktor',
        'subory' => 'redaktor',
        'texty_stranok' => 'redaktor',
        'nova_stranka' => 'admin',
        'bloky' => 'admin',
        'stranky_zmazat' => 'hlavny_admin',
        'preteky' => 'admin',
        'preteky_zmazat' => 'hlavny_admin',
        'vyzvy_rebricek' => 'admin',
        'vzhlad' => 'admin',
        'historia' => 'admin',
        'zalohy' => 'admin',
        'zalohy_stiahnut' => 'hlavny_admin',
        'pouzivatelia' => 'hlavny_admin',
        'migracie' => 'hlavny_admin',
    ];

    public static function jePlatna(string $rola): bool
    {
        return isset(self::UROVEN[$rola]);
    }

    public static function smie(?string $rola, string $opravnenie): bool
    {
        if ($rola === null || !isset(self::UROVEN[$rola]) || !isset(self::OPRAVNENIA[$opravnenie])) {
            return false;
        }
        return self::UROVEN[$rola] >= self::UROVEN[self::OPRAVNENIA[$opravnenie]];
    }
}

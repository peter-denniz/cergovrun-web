<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

/**
 * Zoznam súborov data/*.json a ich zhoda s typmi v adm_obsah.
 * tvar: zoznam = pole objektov (kľúč z poľa `kluc`), jeden = jeden objekt (pevný kľúč), mapa = trate.json (trasa => body).
 */
final class Typy
{
    /** @var array<string, array{typ:string, tvar:string, rozlozenie:string, kluc:string}> */
    public const SUBORY = [
        'novinky.json' => ['typ' => 'novinka', 'tvar' => 'zoznam', 'rozlozenie' => Formatovac::ENTITY, 'kluc' => 'slug'],
        'preteky.json' => ['typ' => 'pretek', 'tvar' => 'zoznam', 'rozlozenie' => Formatovac::ENTITY, 'kluc' => 'slug'],
        'vybehy.json' => ['typ' => 'vybeh', 'tvar' => 'zoznam', 'rozlozenie' => Formatovac::RIADKY, 'kluc' => 'id'],
        'klub.json' => ['typ' => 'klub', 'tvar' => 'jeden', 'rozlozenie' => Formatovac::OBJEKT, 'kluc' => 'klub'],
        'galeria.json' => ['typ' => 'album', 'tvar' => 'jeden', 'rozlozenie' => Formatovac::OBJEKT, 'kluc' => 'galeria'],
        'trate.json' => ['typ' => 'trat', 'tvar' => 'mapa', 'rozlozenie' => Formatovac::TRATE, 'kluc' => ''],
    ];

    /**
     * Anglické texty pretekov (krok 7): zoznam {slug, …anglické polia}. Export ho zapíše len vtedy, keď nejaký pretek
     * má EN text; generátor ho nekopíruje do webov (zlúči ho do stránky /en/), takže bez EN je výstup nezmenený.
     */
    public const EN_PRETEKY = 'preteky.en.json';

    /**
     * Menu a pätička z „Vzhľadu webu“ (krok 11): {menu: {web: [položky]}, patika: {…}}. Export ho zapíše len vtedy, keď je
     * niečo nastavené; generátor ho nekopíruje do webov, takže bez nastavení je výstup nezmenený.
     */
    public const NASTAVENIA = 'nastavenia.json';

    /**
     * Názov a text výzvy Behaj Čergov (krok 8): {nazov, text}. Export ho zapíše len vtedy, keď je výzva v DB aktívna
     * (`vyz_vyzva.aktivna`); generátor ho nekopíruje do webov, takže bez aktívnej výzvy je výstup nezmenený.
     */
    public const VYZVA = 'vyzva.json';

    /**
     * Prepisy textov stránok (Stránky v administrácii): {web: {vystup: {pole: hodnota}}}. Export ho zapíše len vtedy,
     * keď je zverejnená aspoň jedna upravená stránka; generátor ho nekopíruje do webov, takže bez úprav je výstup nezmenený.
     */
    public const TEXTY = 'texty.json';

    /**
     * Vlastné stránky z blokov (úprava 8): zoznam {id, web, slug, nazov, uvod, bloky}. Export ho zapíše len vtedy, keď je
     * zverejnená aspoň jedna vlastná stránka; generátor ho nekopíruje do webov, takže bez nich je výstup nezmenený.
     */
    public const VLASTNE = 'vlastne-stranky.json';

    /** Kľúč v adm_nastavenia pre poznámku `_popis` na začiatku trate.json. */
    public const NASTAVENIE_TRATE_POPIS = 'trate._popis';
}

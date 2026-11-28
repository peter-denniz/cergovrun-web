<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/**
 * Pravá lišta editorov (úprava 9): tlačidlá Uložiť / Náhľad / Zverejniť, ďalšie akcie a potvrdenia, stav,
 * „neuložené zmeny“, posledná úprava, odkazy (web, náhľad, História). Spoločná pre všetky editory.
 *
 * - Tlačidlá hlavného formulára sú mimo neho s atribútom form="id" a s tým istým name/value ako predtým,
 *   takže server dostane presne to isté (aj CSRF je v hlavnom formulári). Enter v poli odošle prvé tlačidlo
 *   formulára v poradí dokumentu – lišta je za obsahom, takže to ostáva „Uložiť“ (resp. skryté prvé tlačidlo).
 * - Malé samostatné formuláre (Zahodiť, Skryť, Zmazať s potvrdením) sa do lišty presúvajú celé (dalsie()).
 * - Vzhľad: obal() vloží lištu do rozloženia obsah + aside; na šírke < 900 px je lišta pruh dole (admin/lista.css).
 * - admin/lista.js: „neuložené zmeny“ pri zmene polí sledovaných formulárov a varovanie pri odchode.
 */
final class Lista
{
    /** @var list<string> */
    private array $hlavne = [];
    /** @var list<string> */
    private array $dalsie = [];
    /** @var list<string> */
    private array $info = [];
    /** @var list<string> */
    private array $odkazy = [];
    private string $stav = '';
    private bool $neulozene = false;

    /** @param list<string> $sledovat id formulárov, ktorých zmena polí = „neuložené zmeny“ */
    public function __construct(private readonly string $nazov, private readonly array $sledovat = [])
    {
    }

    /** Tlačidlo, ktoré odošle formulár $form (atribút form=), voliteľne s name/value. */
    public static function tlacidlo(string $text, string $form, string $name = '', string $value = '', string $trieda = '', string $navyse = ''): string
    {
        return '<button type="submit" form="' . Sablony::e($form) . '"'
            . ($name !== '' ? ' name="' . Sablony::e($name) . '" value="' . Sablony::e($value) . '"' : '')
            . ($trieda !== '' ? ' class="' . Sablony::e($trieda) . '"' : '') . $navyse . '>' . Sablony::e($text) . '</button>';
    }

    /** Uložiť / Náhľad / Zverejniť (name="krok") pre formulár $form. */
    public function kroky(string $form, string $ulozit = 'Uložiť koncept', bool $zverejnit = true): self
    {
        $this->hlavne[] = self::tlacidlo($ulozit, $form, 'krok', 'ulozit');
        $this->hlavne[] = self::tlacidlo('Náhľad', $form, 'krok', 'nahlad');
        if ($zverejnit) {
            $this->hlavne[] = self::tlacidlo('Zverejniť', $form, 'krok', 'zverejnit', 'hlavne');
        }
        return $this;
    }

    /** Hlavné tlačidlo (viditeľné aj v pruhu na mobile). */
    public function hlavne(string $html): self
    {
        if ($html !== '') {
            $this->hlavne[] = $html;
        }
        return $this;
    }

    /** Ďalšia akcia alebo celý malý formulár (na mobile v rozbaľovaní „Ďalšie“). */
    public function dalsie(string $html): self
    {
        if ($html !== '') {
            $this->dalsie[] = $html;
        }
        return $this;
    }

    /** Stav položky ako HTML (značky .stav). */
    public function stav(string $html): self
    {
        $this->stav = $html;
        return $this;
    }

    public function info(string $html): self
    {
        if ($html !== '') {
            $this->info[] = $html;
        }
        return $this;
    }

    /** Posledná úprava (ak sú v dátach): kedy (Y-m-d H:i:s) a kto. */
    public function upravene(string $kedy, string $kto = ''): self
    {
        if ($kedy === '') {
            return $this;
        }
        $cas = date_create($kedy);
        // čas v DB je UTC (rovnako ako v zoznamoch administrácie)
        return $this->info('Posledná úprava: ' . Sablony::e($cas !== false ? $cas->format('j. n. Y H:i') . ' UTC' : $kedy)
            . ($kto !== '' ? ' · ' . Sablony::e($kto) : ''));
    }

    public function odkaz(string $text, string $href, bool $novaKarta = false): self
    {
        if ($href !== '') {
            $this->odkazy[] = '<a href="' . Sablony::e($href) . '"' . ($novaKarta ? ' target="_blank" rel="noopener"' : '') . '>' . Sablony::e($text) . '</a>';
        }
        return $this;
    }

    /** Formulár sa zobrazil s neuloženými údajmi (chyba, náhľad, pridanie bloku) – lišta hneď hlási neuložené zmeny. */
    public function neulozene(bool $ano = true): self
    {
        $this->neulozene = $this->neulozene || $ano;
        return $this;
    }

    public function html(): string
    {
        $h = '<aside class="lista" aria-label="' . Sablony::e('Akcie: ' . $this->nazov) . '"'
            . ($this->sledovat !== [] ? ' data-sleduj="' . Sablony::e(implode(' ', $this->sledovat)) . '"' : '')
            . ($this->neulozene ? ' data-neulozene="1"' : '') . '>'
            . '<p class="lista-nazov">' . Sablony::e($this->nazov) . '</p>';
        if ($this->stav !== '') {
            $h .= '<p class="lista-stav">' . $this->stav . '</p>';
        }
        $h .= '<p class="lista-neulozene" role="status"' . ($this->neulozene ? '' : ' hidden') . '>Neuložené zmeny</p>';
        if ($this->hlavne !== []) {
            $h .= '<div class="lista-hlavne">' . implode('', $this->hlavne) . '</div>';
        }
        if ($this->dalsie !== [] || $this->info !== [] || $this->odkazy !== []) {
            $h .= '<details class="lista-viac" open><summary>Ďalšie akcie a informácie</summary>';
            if ($this->dalsie !== []) {
                $h .= '<div class="lista-dalsie">' . implode('', $this->dalsie) . '</div>';
            }
            foreach ($this->info as $i) {
                $h .= '<p class="male">' . $i . '</p>';
            }
            if ($this->odkazy !== []) {
                $h .= '<ul class="lista-odkazy"><li>' . implode('</li><li>', $this->odkazy) . '</li></ul>';
            }
            $h .= '</details>';
        }
        return $h . '</aside>';
    }

    /** Obsah editora + lišta vpravo (sticky); CSS a JS pridá Sablony::stranka podľa triedy s-listou. */
    public function obal(string $obsah): string
    {
        return '<div class="s-listou"><div class="s-listou-obsah">' . $obsah . '</div>' . $this->html() . '</div>';
    }
}

<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/** Odosielanie e-mailov. Lokálne SuborovaPosta (zápis do súboru), na serveri SMTP (doplní sa pred nasadením). */
interface Posta
{
    public function posli(string $komu, string $predmet, string $text): void;
}

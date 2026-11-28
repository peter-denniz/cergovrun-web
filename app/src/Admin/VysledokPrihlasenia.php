<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use DateTimeImmutable;

final readonly class VysledokPrihlasenia
{
    /** @param array<string, mixed>|null $pouzivatel */
    public function __construct(
        public StavPrihlasenia $stav,
        public ?array $pouzivatel = null,
        public ?DateTimeImmutable $blokovaneDo = null,
    ) {
    }
}

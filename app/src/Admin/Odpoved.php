<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/** HTTP odpoveď s bezpečnostnými hlavičkami (skripty len z vlastnej adresy, bez rámcov, bez Referer – v adresách sú tokeny). */
final class Odpoved
{
    public const HLAVICKY = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self'; form-action 'self';"
            . " frame-ancestors 'none'; base-uri 'none'",
    ];

    /** @var array<string, string> */
    public array $hlavicky;

    /** Súbor, ktorý sa pošle namiesto `telo` (stiahnutie zálohy; číta sa po častiach, nie do pamäte). */
    public ?string $subor = null;

    /** @param array<string, string> $hlavicky */
    public function __construct(public int $status, public string $telo = '', array $hlavicky = [])
    {
        $this->hlavicky = $hlavicky + self::HLAVICKY;
    }

    public static function presmeruj(string $kam): self
    {
        return new self(303, '', ['Location' => $kam]);
    }
}

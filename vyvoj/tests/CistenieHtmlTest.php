<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Obsah\CistenieHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Povolené adresy odkazov v texte z editora: http(s), mailto, súbor z knižnice media/subory/<súbor>, kotva #id. */
final class CistenieHtmlTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function dobre(): array
    {
        return [
            'súbor z knižnice' => ['media/subory/x.pdf'],
            'súbor s príponou a hashom' => ['media/subory/vyhlasenie-2026-a1b2c3d4.pdf'],
            'gpx' => ['media/subory/trat_1.gpx'],
            'kotva' => ['#klub-dane'],
            'https' => ['https://example.sk/media/subory/x.pdf'],
            'mailto' => ['mailto:a@b.sk'],
        ];
    }

    #[DataProvider('dobre')]
    public function testPovoleny(string $href): void
    {
        self::assertSame($href, CistenieHtml::odkaz($href));
        self::assertSame('<p><a href="' . $href . '">t</a></p>', CistenieHtml::cisti('<p><a href="' . $href . '" onclick="x()">t</a></p>'));
    }

    /** @return array<string, array{string}> */
    public static function zle(): array
    {
        return [
            'späť v ceste' => ['media/subory/../config.php'],
            'späť na začiatku' => ['../media/subory/x.pdf'],
            'dve bodky v názve' => ['media/subory/a..pdf'],
            'protokolová adresa bez schémy' => ['//evil'],
            'cudzí web bez schémy' => ['//evil.sk/media/subory/x.pdf'],
            'javascript' => ['javascript:alert(1)'],
            'data' => ['data:text/html,<b>x</b>'],
            'fotka z knižnice' => ['media/fotky/x.jpg'],
            'fotka v koreni media' => ['media/x-960.jpg'],
            'spätné lomky' => ['media\\subory\\x.pdf'],
            'úvodné spätné lomky' => ['\\\\evil\\x'],
            'absolútna cesta' => ['/media/subory/x.pdf'],
            'bez súboru' => ['media/subory/'],
            'podpriečinok' => ['media/subory/a/b.pdf'],
            'skrytý súbor' => ['media/subory/.htaccess'],
            'iný priečinok' => ['galeria/x.pdf'],
            'prázdna kotva' => ['#'],
            'kotva s medzerou' => ['#a b'],
            'kotva začína číslom' => ['#1x'],
            'kotva so schémou' => ['#javascript:alert(1)'],
            'percentá' => ['media/subory/%2e%2e/x.pdf'],
            'dotaz' => ['media/subory/x.pdf?a=1'],
        ];
    }

    #[DataProvider('zle')]
    public function testOdmietnuty(string $href): void
    {
        self::assertNull(CistenieHtml::odkaz($href));
        self::assertSame('<p>t</p>', CistenieHtml::cisti('<p><a href="' . htmlspecialchars($href) . '">t</a></p>'), 'odkaz sa rozbalí na text');
    }

    public function testKotvyIduVypnutAleSuboryOstavaju(): void
    {
        self::assertNull(CistenieHtml::odkaz('#klub-dane', false));
        self::assertSame('media/subory/x.pdf', CistenieHtml::odkaz('media/subory/x.pdf', false));
        self::assertSame('<p>a <a href="media/subory/x.pdf">b</a></p>',
            CistenieHtml::cisti('<p><a href="#x">a</a> <a href="media/subory/x.pdf">b</a></p>', CistenieHtml::ZNACKY, false));
    }

    public function testNezmeneneCisteHtmlProjdeBajtovo(): void
    {
        $h = '<p>Text <a href="https://example.sk/a?b=1&amp;c=2">odkaz</a> a <b>tučné</b>.</p>';
        self::assertSame($h, CistenieHtml::cisti($h));
    }
}
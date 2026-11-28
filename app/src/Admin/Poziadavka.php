<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/** HTTP požiadavka administrácie (na webe z $_GET/$_POST/$_SERVER, v testoch zostavená ručne). */
final readonly class Poziadavka
{
    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     * @param array<string, list<array{meno:string, cesta:string, chyba:int}>> $subory nahraté súbory podľa poľa
     *        formulára (Web ich zostaví z $_FILES a overí is_uploaded_file; cesta = dočasný súbor PHP)
     */
    public function __construct(
        public string $metoda,
        public array $get = [],
        public array $post = [],
        public string $ip = '0.0.0.0',
        public array $subory = [],
    ) {
    }

    /** @return list<array{meno:string, cesta:string, chyba:int}> */
    public function subory(string $pole): array
    {
        return $this->subory[$pole] ?? [];
    }

    public function akcia(): string
    {
        return $this->get('a');
    }

    /** Hodnota z GET ako text; pole alebo chýbajúca hodnota = ''. */
    public function get(string $kluc): string
    {
        $v = $this->get[$kluc] ?? '';
        return is_string($v) ? $v : '';
    }

    public function post(string $kluc): string
    {
        $v = $this->post[$kluc] ?? '';
        return is_string($v) ? $v : '';
    }
}

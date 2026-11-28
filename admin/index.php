<?php
declare(strict_types=1);

// Tenký vstup administrácie vo webroote. Kód je v app/ (na serveri mimo webrootu).
// Iné umiestnenie app/ na serveri: premenná prostredia CERGOVRUN_APP (cesta k priečinku app).
require (getenv('CERGOVRUN_APP') ?: dirname(__DIR__) . '/app') . '/bootstrap.php';

Cergovrun\Admin\Web::spusti();

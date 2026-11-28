<?php
declare(strict_types=1);

// Smerovač pre lokálny test administrácie (z koreňa repa):
//   php -S 127.0.0.1:8080 vyvoj/lokalny-server.php
// Pustí len /admin/ (vrátane náhľadov /admin/index.php/nahlad/… a admin/editor.js) a /web/ = zverejnený web
// z config zverejnenie_ciel. Zvyšok repa (config/, app/, vyvoj/posta/) cez server nie je dostupný.
$cesta = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
if ($cesta === '/' || $cesta === '/admin') {
    header('Location: /admin/', true, 302);
    return true;
}
if ($cesta === '/admin/' || $cesta === '/admin/index.php' || str_starts_with($cesta, '/admin/index.php/')) {
    require dirname(__DIR__) . '/admin/index.php';
    return true;
}

$typy = [
    'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
    'json' => 'application/json; charset=utf-8', 'svg' => 'image/svg+xml', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'ico' => 'image/x-icon', 'woff2' => 'font/woff2',
    'gpx' => 'application/gpx+xml', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8',
];
$vydaj = static function (string $zaklad, string $relativna) use ($typy): bool {
    $zaklad = realpath($zaklad);
    if ($zaklad === false || preg_match('~(^|/)\.~', $relativna)) {
        return false; // aj .. a skryté súbory (.htaccess)
    }
    $subor = $zaklad . '/' . $relativna;
    if (is_dir($subor)) {
        if ($relativna !== '' && !str_ends_with($relativna, '/')) {
            header('Location: ' . $_SERVER['REQUEST_URI'] . '/', true, 301);
            return true;
        }
        $subor .= '/index.html';
    }
    $skutocny = realpath($subor);
    $pripona = strtolower(pathinfo($subor, PATHINFO_EXTENSION));
    if ($skutocny === false || !is_file($skutocny) || !str_starts_with($skutocny, $zaklad . DIRECTORY_SEPARATOR) || !isset($typy[$pripona])) {
        return false;
    }
    header('Content-Type: ' . $typy[$pripona]);
    header('Cache-Control: no-store');
    readfile($skutocny);
    return true;
};

if ($cesta === '/admin/editor.js' && $vydaj(dirname(__DIR__) . '/admin', 'editor.js')) {
    return true;
}
if ($cesta === '/admin/nahravanie.js' && $vydaj(dirname(__DIR__) . '/admin', 'nahravanie.js')) {
    return true;
}
if ($cesta === '/admin/riadky.js' && $vydaj(dirname(__DIR__) . '/admin', 'riadky.js')) {
    return true;
}
if (($cesta === '/admin/lista.js' || $cesta === '/admin/lista.css') && $vydaj(dirname(__DIR__) . '/admin', basename($cesta))) {
    return true;
}
if ($cesta === '/web') {
    header('Location: /web/', true, 302);
    return true;
}
if (str_starts_with($cesta, '/web/')) {
    require dirname(__DIR__) . '/app/bootstrap.php';
    $ciel = (string) (Cergovrun\Konfig::nacitaj()['zverejnenie_ciel'] ?? '');
    $relativna = substr($cesta, strlen('/web/'));
    if ($relativna === '') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>Zverejnený web (lokálne)</title><h1>Zverejnený web</h1><ul>';
        foreach (is_dir($ciel) ? (scandir($ciel) ?: []) : [] as $d) {
            if ($d[0] !== '.' && is_dir($ciel . '/' . $d)) {
                $h = htmlspecialchars($d, ENT_QUOTES, 'UTF-8');
                echo '<li><a href="/web/' . $h . '/">' . $h . '</a></li>';
            }
        }
        echo '</ul><p>Prázdne? V administrácii zverejnite článok alebo kliknite „Zverejniť web znova“.</p>';
        return true;
    }
    if ($ciel !== '' && $vydaj($ciel, $relativna)) {
        return true;
    }
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Lokálny server ukazuje len /admin/ a /web/ (zverejnený web)\n";
return true;

<?php
declare(strict_types=1);

// Smerovač pre lokálny test administrácie (z koreňa repa):
//   php -S 127.0.0.1:8080 vyvoj/lokalny-server.php
// Pustí len /admin/; zvyšok repa (config/, app/, vyvoj/posta/) cez server nie je dostupný.
$cesta = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($cesta === '/' || $cesta === '/admin') {
    header('Location: /admin/', true, 302);
    return true;
}
if ($cesta === '/admin/' || $cesta === '/admin/index.php') {
    require dirname(__DIR__) . '/admin/index.php';
    return true;
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Lokálny server ukazuje len /admin/\n";
return true;

<?php
// Router für `php -S` im Test: bildet die .htaccess-Sperren von Apache nach (der eingebaute Server kennt keine).
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
foreach (['/storage/', '/config/', '/database/', '/bin/', '/tools/', '/tests/'] as $blocked) {
    if (str_starts_with($path, $blocked)) {
        http_response_code(403);
        echo 'Forbidden';
        return true;
    }
}
return false; // sonst normal ausliefern

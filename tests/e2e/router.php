<?php

// Test double of install.exponential.earth for the end-to-end runs: php -S 127.0.0.1:PORT tests/e2e/router.php
// with EXP_E2E_WWW pointing at the fixture folder that tests/e2e/build-fixtures.sh made.

$www = getenv('EXP_E2E_WWW') ?: __DIR__ . '/../../build/www';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$channel = preg_replace('/[^a-z]/', '', $_GET['channel'] ?? 'stable');
file_put_contents("$www/access.log", sprintf("%s %s %s %s\n", gmdate('c'), $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['HTTP_USER_AGENT'] ?? '-'), FILE_APPEND);

$map = [
    '/installer.sh' => ['installer.sh', 'text/x-shellscript'],
    '/minisign.pub' => ['minisign.pub', 'text/plain'],
    '/expinstaller/script/ps1' => ['install.ps1', 'text/plain'],
    '/installer.bat' => ['installer.bat', 'text/plain'],
    '/expinstaller/script/bat' => ['installer.bat', 'text/plain'],
    '/api/v1/manifest' => ["manifest-$channel.json", 'application/json'],
    '/api/v1/manifest.minisig' => ["manifest-$channel.json.minisig", 'text/plain'],
];
if ($path === '/api/v1/report' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    file_put_contents("$www/reports.log", file_get_contents('php://input') . "\n", FILE_APPEND);
    http_response_code(204);
    return true;
}
if (isset($map[$path])) {
    [$file, $type] = $map[$path];
} elseif (preg_match('#^/api/v1/recipes/([a-z0-9-]+)$#', $path, $m)) {
    [$file, $type] = ["recipes/{$m[1]}.yaml", 'application/yaml'];
} elseif (preg_match('#^/dl/([A-Za-z0-9._/-]+)$#', $path, $m) && !str_contains($m[1], '..')) {
    [$file, $type] = ["dl/{$m[1]}", 'application/octet-stream'];
} else {
    http_response_code(404);
    echo "not found\n";
    return true;
}
if (!is_file("$www/$file")) {
    http_response_code(404);
    echo "not found\n";
    return true;
}
header("Content-Type: $type");
header('Content-Length: ' . filesize("$www/$file"));
while (ob_get_level() > 0) {
    ob_end_flush();
}
$fh = fopen("$www/$file", 'rb');
while (!feof($fh)) {
    echo fread($fh, 1 << 20);
    flush();
}
fclose($fh);
return true;

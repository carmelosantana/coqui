<?php

declare(strict_types=1);

use CoquiBot\Coqui\Api\ChatApi;
use CoquiBot\Coqui\Config\BootManager;
use CoquiBot\Coqui\Config\OpenClawConfig;

require dirname(__DIR__) . '/vendor/autoload.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$origin = getenv('COQUI_API_ORIGIN', true);
if ($origin && $origin !== '*' && $origin === ($_SERVER['HTTP_ORIGIN'] ?? null)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}
$key = getenv('COQUI_API_KEY', true);
if (!$key || !hash_equals('Bearer ' . $key, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    http_response_code(401);
    echo '{"error":"Unauthorized"}';
    exit;
}

try {
    $path = getenv('COQUI_SERVER_CONFIG', true);
    $config = $path ? OpenClawConfig::fromFile($path) : OpenClawConfig::fromArray([]);
    $boot = new BootManager($config, getenv('COQUI_SERVER_WORKDIR', true), getenv('COQUI_WORKSPACE', true) ?: null);
    [$code, $data] = (new ChatApi($boot, $config))->handle(
        $_SERVER['REQUEST_METHOD'],
        explode('?', $_SERVER['REQUEST_URI'], 2)[0],
        file_get_contents('php://input', false, null, 0, 131073),
    );
} catch (DomainException $e) {
    [$code, $data] = [409, ['error' => $e->getMessage()]];
} catch (InvalidArgumentException) {
    [$code, $data] = [404, ['error' => 'Unknown session or turn']];
} catch (JsonException) {
    [$code, $data] = [400, ['error' => 'Invalid JSON']];
} catch (Throwable) {
    [$code, $data] = [500, ['error' => 'Request failed']];
}
http_response_code($code);
echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

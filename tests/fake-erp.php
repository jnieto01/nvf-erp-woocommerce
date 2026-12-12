<?php
// ERP falso para los tests (php -S … tests/fake-erp.php): guarda cada pedido recibido en
// $DIR/requests.jsonl y responde el próximo código de $DIR/answers (uno por línea; 200 si no hay).
declare(strict_types=1);

$dir = getenv('NVF_FAKE_ERP_DIR') ?: sys_get_temp_dir() . '/nvf-fake-erp';
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_X_NVF_')) {
        $headers[str_replace('_', '-', substr($k, 5))] = $v;
    }
}
file_put_contents("$dir/requests.jsonl", json_encode(['path' => $_SERVER['REQUEST_URI'], 'headers' => $headers, 'body' => file_get_contents('php://input')]) . "\n", FILE_APPEND | LOCK_EX);
if (str_starts_with($_SERVER['REQUEST_URI'], '/api/erp/public/v1/media/') && is_file("$dir/media.png")) {
    header('Content-Type: image/png');
    readfile("$dir/media.png");
    return;
}
$fp = fopen("$dir/answers", 'c+');
flock($fp, LOCK_EX);
$lines = array_values(array_filter(explode("\n", stream_get_contents($fp))));
$line = $lines === [] ? '200' : (string) array_shift($lines);
$code = (int) $line; // «200 sandbox»: responde como el sandbox de integraciones
ftruncate($fp, 0);
rewind($fp);
fwrite($fp, implode("\n", $lines));
flock($fp, LOCK_UN);
http_response_code($code);
echo str_contains($line, 'sandbox') ? '{"mode":"sandbox"}' : '{}';

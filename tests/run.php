<?php
/**
 * Tests del plugin dentro de un WordPress con WooCommerce: make test (wp eval-file).
 * Cada test arma lo suyo; el secreto es aleatorio en cada corrida.
 */

use NvfErp\StoreSdk\Signature;
use NvfErp\WooCommerce\Outbound;
use NvfErp\WooCommerce\SecretBox;
use NvfErp\WooCommerce\Settings;

$GLOBALS['nvf_checks'] = 0;
$GLOBALS['nvf_failed'] = [];

function check(bool $ok, string $what): void
{
    $GLOBALS['nvf_checks']++;
    if (!$ok) {
        $GLOBALS['nvf_failed'][] = $what;
        fwrite(STDERR, "  ✗ $what\n");
    }
}

function same(mixed $want, mixed $got, string $what): void
{
    check($want === $got, $what . ($want === $got ? '' : ': esperaba ' . var_export($want, true) . ', llegó ' . var_export($got, true)));
}

/** Un aviso del ERP a la ruta del plugin, firmado (o no) como lo firma el ERP. */
function push(string $type, array $data, array $opts = []): WP_REST_Response
{
    $body = $opts['body'] ?? json_encode(['type' => $type, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ts = (string) ($opts['ts'] ?? time());
    $req = new WP_REST_Request('POST', '/nvf-erp/v1/push');
    $req->set_header('Content-Type', 'application/json');
    $req->set_header('X-NVF-Event-Id', $opts['event'] ?? 'ev-' . bin2hex(random_bytes(8)));
    $req->set_header('X-NVF-Timestamp', $ts);
    $req->set_header('X-NVF-Signature', Signature::sign($opts['secret'] ?? $GLOBALS['nvf_secret'], $ts, $body));
    $req->set_header('X-NVF-Version', '1');
    $req->set_body($body);
    return rest_do_request($req);
}

// ── ERP falso ──────────────────────────────────────────────────────────────────────

const FAKE_PORT = 4899;
$fakeDir = sys_get_temp_dir() . '/nvf-fake-erp-' . getmypid();
mkdir($fakeDir);
putenv("NVF_FAKE_ERP_DIR=$fakeDir");
$fake = proc_open(['php', '-S', '127.0.0.1:' . FAKE_PORT, __DIR__ . '/fake-erp.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['NVF_FAKE_ERP_DIR' => $fakeDir]);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', FAKE_PORT); $i++) {
    usleep(50000);
}

function fake_answers(int|string ...$codes): void
{
    file_put_contents(getenv('NVF_FAKE_ERP_DIR') . '/answers', implode("\n", $codes));
    @unlink(getenv('NVF_FAKE_ERP_DIR') . '/requests.jsonl');
}

/** @return list<array{path: string, headers: array<string, string>, body: string}> */
function fake_requests(): array
{
    $f = getenv('NVF_FAKE_ERP_DIR') . '/requests.jsonl';
    return is_file($f) ? array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", file_get_contents($f)))) : [];
}

/** Corre las tareas del plugin que estén en cola (sin esperar al cron). */
function run_queue(): void
{
    $ids = as_get_scheduled_actions(['group' => 'nvf-erp', 'status' => ActionScheduler_Store::STATUS_PENDING, 'date' => gmdate('Y-m-d H:i:s', time() + 1), 'per_page' => 100], 'ids');
    foreach ($ids as $id) {
        ActionScheduler::runner()->process_action($id, 'tests');
    }
}

function clear_queue(): void
{
    foreach (['nvf_erp_wc_send', 'nvf_erp_wc_images'] as $hook) {
        as_unschedule_all_actions($hook);
    }
}

function queued(string $type, int $orderId, int $attempt = 0): bool
{
    return Outbound::pending([$type, $orderId, $attempt]);
}

// ── Preparación ────────────────────────────────────────────────────────────────────

// Lo que el sitio tenía configurado vuelve al terminar (los tests usan un ERP falso)
$kept = [];
foreach (['nvf_erp_wc_secret', 'nvf_erp_wc_webhook_url', 'nvf_erp_wc_settings', 'woocommerce_currency'] as $option) {
    $kept[$option] = get_option($option, null);
}
$GLOBALS['nvf_secret'] = 'whsec_test_' . bin2hex(random_bytes(16));
SecretBox::put($GLOBALS['nvf_secret']);
update_option('nvf_erp_wc_webhook_url', 'http://127.0.0.1:' . FAKE_PORT . '/api/erp/public/v1/hooks/webstore/canal-de-prueba', false);
delete_option('nvf_erp_wc_settings');
update_option('woocommerce_currency', 'USD');
// Sin correos en los tests (armarlos con su CSS gasta memoria y no prueba nada del plugin)
add_filter('pre_wp_mail', '__return_false');
foreach (WC()->mailer()->get_emails() as $email) {
    add_filter('woocommerce_email_enabled_' . $email->id, '__return_false');
}
$run = 'T' . substr(bin2hex(random_bytes(3)), 0, 6); // los SKU de esta corrida
$GLOBALS['nvf_run'] = $run;

$filter = $args[0] ?? '';
foreach (glob(__DIR__ . '/test-*.php') as $file) {
    require $file;
}
foreach (get_defined_functions()['user'] as $fn) {
    if (!str_starts_with($fn, 'test_') || ($filter !== '' && !str_contains($fn, $filter))) {
        continue;
    }
    $before = count($GLOBALS['nvf_failed']);
    clear_queue();
    fake_answers();
    try {
        $fn();
    } catch (Throwable $e) {
        check(false, "$fn lanzó " . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
    echo (count($GLOBALS['nvf_failed']) === $before ? '✓ ' : '✗ ') . $fn . "\n";
}

proc_terminate($fake);
foreach ($kept as $option => $value) {
    $value === null ? delete_option($option) : update_option($option, $value, false);
}
array_map('unlink', glob("$fakeDir/*"));
rmdir($fakeDir);
$failed = count($GLOBALS['nvf_failed']);
printf("\n%d comprobaciones, %d fallidas (WordPress %s, WooCommerce %s, PHP %s)\n", $GLOBALS['nvf_checks'], $failed, get_bloginfo('version'), WC()->version, PHP_VERSION);
if ($failed > 0) {
    exit(1);
}

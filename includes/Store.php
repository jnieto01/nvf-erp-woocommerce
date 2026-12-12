<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

use NvfErp\StoreSdk\Idempotency\IdempotencyStore;

defined('ABSPATH') || exit;

/**
 * Las dos tablas del plugin:
 * - nvf_erp_events: los avisos del ERP ya aplicados (30 días), para no aplicar dos veces
 *   uno que llega repetido;
 * - nvf_erp_log: el registro de envíos y recepciones que se ve en WooCommerce › NVF ERP.
 */
final class Store implements IdempotencyStore
{
    private const DB_VERSION = '1';
    private const LOG_KEEP = 1000;

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$wpdb->prefix}nvf_erp_events (
  event_id varchar(160) NOT NULL,
  applied_at datetime NOT NULL,
  PRIMARY KEY  (event_id),
  KEY applied_at (applied_at)
) $charset;");
        dbDelta("CREATE TABLE {$wpdb->prefix}nvf_erp_log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  direction varchar(3) NOT NULL,
  type varchar(20) NOT NULL,
  ref varchar(191) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL,
  detail text NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at)
) $charset;");
        update_option('nvf_erp_wc_db_version', self::DB_VERSION, false);
    }

    public static function maybe_upgrade(): void
    {
        if (get_option('nvf_erp_wc_db_version') !== self::DB_VERSION) {
            self::install();
        }
    }

    public static function register_cleanup(): void
    {
        add_action('nvf_erp_wc_cleanup', [self::class, 'cleanup']);
        add_action('init', static function (): void {
            if (function_exists('as_has_scheduled_action') && !as_has_scheduled_action('nvf_erp_wc_cleanup', [], Plugin::GROUP)) {
                as_schedule_recurring_action(time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, 'nvf_erp_wc_cleanup', [], Plugin::GROUP);
            }
        });
    }

    /** Una vez por día: los eventos de más de 30 días y el registro más allá de 1000 filas. */
    public static function cleanup(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}nvf_erp_events WHERE applied_at < %s", gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS)));
        $cut = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}nvf_erp_log ORDER BY id DESC LIMIT 1 OFFSET %d", self::LOG_KEEP));
        if ($cut > 0) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}nvf_erp_log WHERE id <= %d", $cut));
        }
    }

    public function has(string $eventId): bool
    {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->prefix}nvf_erp_events WHERE event_id = %s", $eventId));
    }

    public function remember(string $eventId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->prefix}nvf_erp_events (event_id, applied_at) VALUES (%s, %s)", $eventId, gmdate('Y-m-d H:i:s')));
    }

    /**
     * @param 'out'|'in' $direction
     * @param 'ok'|'queued'|'retry'|'failed'|'rejected'|'skipped' $status
     */
    public static function log(string $direction, string $type, string $ref, string $status, string $detail = ''): void
    {
        global $wpdb;
        $wpdb->insert("{$wpdb->prefix}nvf_erp_log", [
            'created_at' => gmdate('Y-m-d H:i:s'),
            'direction' => $direction,
            'type' => substr($type, 0, 20),
            'ref' => substr($ref, 0, 191),
            'status' => $status,
            'detail' => substr($detail, 0, 2000),
        ]);
    }

    /** @return list<array<string, string>> */
    public static function recent(int $limit = 50): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT created_at, direction, type, ref, status, detail FROM {$wpdb->prefix}nvf_erp_log ORDER BY id DESC LIMIT %d", $limit), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }
}

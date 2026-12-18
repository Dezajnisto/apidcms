<?php
/**
 * VisitEvent — named actions (goals) counted without cookies.
 *
 * A site calls the endpoint when something worth counting happens: a form was
 * sent, a CTA was clicked, a file was downloaded. The beacon carries only the
 * event name (and optionally the page path) — no user id, no properties that
 * could identify a person.
 *
 * Rows are aggregated per day × name × page, so a busy site adds a handful of
 * rows a day instead of one row per click.
 *
 * Usage (browser):
 *   navigator.sendBeacon('/stats/event', JSON.stringify({name: 'form_sent'}));
 *
 * Usage (server):
 *   VisitEvent::record($db, 'form_sent', '/contacts');
 */

namespace Core;

class VisitEvent
{
    public const TABLE = 'visit_event';

    /** Event names are shown in the admin, so keep them boring and short. */
    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9_\-\.]{0,63}$/';

    public static function initTable(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS visit_event (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_date TEXT NOT NULL,
                event_name TEXT NOT NULL,
                page_url TEXT NOT NULL DEFAULT '',
                hit_count INTEGER NOT NULL DEFAULT 0,
                UNIQUE(event_date, event_name, page_url)
            )
        ");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_visit_event_date ON visit_event(event_date)");
    }

    /**
     * Count one occurrence. Returns false when the name is not acceptable.
     */
    public static function record(Database $db, string $name, string $page = ''): bool
    {
        $name = strtolower(trim($name));
        if (!preg_match(self::NAME_PATTERN, $name)) {
            return false;
        }

        try {
            self::initTable($db);

            $page = self::normalizePage($page);
            $today = date('Y-m-d');

            $db->query(
                "INSERT INTO " . self::TABLE . " (event_date, event_name, page_url, hit_count)
                 VALUES (?, ?, ?, 1)
                 ON CONFLICT(event_date, event_name, page_url)
                 DO UPDATE SET hit_count = hit_count + 1",
                [$today, $name, $page]
            );

            return true;
        } catch (\Throwable $e) {
            error_log('VisitEvent::record: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Event totals for a period.
     *
     * @return array<int, array{event_name:string, hits:int}>
     */
    public static function getTop(Database $db, int $days = 30, int $limit = 20): array
    {
        try {
            self::initTable($db);
            $since = date('Y-m-d', strtotime('-' . max(1, $days) . ' days'));

            return $db->query(
                "SELECT event_name, SUM(hit_count) AS hits FROM " . self::TABLE . "
                 WHERE event_date >= ? GROUP BY event_name ORDER BY hits DESC LIMIT ?",
                [$since, $limit]
            )->fetchAll();
        } catch (\Throwable $e) {
            error_log('VisitEvent::getTop: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Total number of events in a period, for the KPI card.
     */
    public static function getTotal(Database $db, int $days = 30): int
    {
        try {
            self::initTable($db);
            $since = date('Y-m-d', strtotime('-' . max(1, $days) . ' days'));

            return (int)$db->query(
                "SELECT COALESCE(SUM(hit_count), 0) AS c FROM " . self::TABLE . " WHERE event_date >= ?",
                [$since]
            )->fetch()['c'];
        } catch (\Throwable $e) {
            error_log('VisitEvent::getTotal: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Pages where events happen: "where do people convert".
     *
     * @return array<int, array{page_url:string, hits:int}>
     */
    public static function getPages(Database $db, int $days = 30, int $limit = 10): array
    {
        try {
            self::initTable($db);
            $since = date('Y-m-d', strtotime('-' . max(1, $days) . ' days'));

            return $db->query(
                "SELECT page_url, SUM(hit_count) AS hits FROM " . self::TABLE . "
                 WHERE event_date >= ? AND page_url <> ''
                 GROUP BY page_url ORDER BY hits DESC LIMIT ?",
                [$since, $limit]
            )->fetchAll();
        } catch (\Throwable $e) {
            error_log('VisitEvent::getPages: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Events by day, for the chart.
     *
     * @return array<int, array{event_date:string, hits:int}>
     */
    public static function getDaily(Database $db, int $days = 30): array
    {
        try {
            self::initTable($db);
            $since = date('Y-m-d', strtotime('-' . max(1, $days) . ' days'));

            return $db->query(
                "SELECT event_date, SUM(hit_count) AS hits FROM " . self::TABLE . "
                 WHERE event_date >= ? GROUP BY event_date ORDER BY event_date ASC",
                [$since]
            )->fetchAll();
        } catch (\Throwable $e) {
            error_log('VisitEvent::getDaily: ' . $e->getMessage());
            return [];
        }
    }

    public static function cleanupIfDue(Database $db, int $days): void
    {
        try {
            $today = date('Y-m-d');
            $row = $db->query(
                "SELECT setting_value FROM system_settings WHERE setting_key = 'stats_events_cleanup'"
            )->fetch();
            if ($row && (string)$row['setting_value'] === $today) {
                return;
            }

            $cutoff = date('Y-m-d', strtotime('-' . max(7, $days) . ' days'));
            $db->exec("DELETE FROM " . self::TABLE . " WHERE event_date < '{$cutoff}'");

            $db->query(
                "INSERT INTO system_settings (setting_key, setting_value, setting_type)
                 VALUES ('stats_events_cleanup', ?, 'string')
                 ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value,
                 updated_at = CURRENT_TIMESTAMP",
                [$today]
            );
        } catch (\Throwable $e) {
            error_log('VisitEvent::cleanupIfDue: ' . $e->getMessage());
        }
    }

    private static function normalizePage(string $page): string
    {
        $path = parse_url($page, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return '';
        }
        if (!mb_check_encoding($path, 'UTF-8')) {
            return '';
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }

        return substr($path, 0, 512);
    }
}
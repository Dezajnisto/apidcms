<?php
/**
 * VisitSession — visits reconstructed from page views, without cookies.
 *
 * A visit is a chain of page views from the same visitor with less than 30
 * minutes between them. The visitor is recognised by a hash of IP + User-Agent
 * + site salt + calendar day, so:
 *   - nothing is stored on the visitor's device (no cookie, no localStorage);
 *   - the hash cannot be used to follow a person from one day to the next;
 *   - the same person on the same day is still counted as one visitor.
 *
 * Because the chain is rebuilt on the server, bounce rate, visit duration,
 * pages per visit, entry/exit pages and journeys need no JavaScript at all.
 * Duration follows the same rule as Plausible: last hit minus first hit, so a
 * single-page visit has zero duration and counts as a bounce.
 *
 * Usage:
 *   VisitSession::initTable($db);
 *   VisitSession::touch($db, '/blog/post', '...raw uri...');  // on every hit
 *   VisitSession::getSummary($db, 30);
 */

namespace Core;

class VisitSession
{
    public const TABLE = 'visit_session';

    /** Inactivity gap that closes a visit, in seconds. */
    public const GAP = 1800;

    /** How many steps of the path chain are kept per visit. */
    private const MAX_STEPS = 15;

    /**
     * Create the table if it is missing.
     */
    public static function initTable(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS visit_session (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                visitor TEXT NOT NULL,
                session_day TEXT NOT NULL,
                start_ts INTEGER NOT NULL,
                last_ts INTEGER NOT NULL,
                hits INTEGER NOT NULL DEFAULT 1,
                entry_path TEXT NOT NULL DEFAULT '',
                exit_path TEXT NOT NULL DEFAULT '',
                path TEXT NOT NULL DEFAULT '',
                referrer TEXT NOT NULL DEFAULT '',
                source TEXT NOT NULL DEFAULT 'direct',
                utm_source TEXT NOT NULL DEFAULT '',
                utm_medium TEXT NOT NULL DEFAULT '',
                utm_campaign TEXT NOT NULL DEFAULT '',
                device TEXT NOT NULL DEFAULT '',
                browser TEXT NOT NULL DEFAULT ''
            )
        ");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_visit_session_day ON visit_session(session_day)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_visit_session_visitor ON visit_session(visitor, last_ts)");
    }

    /**
     * Append a page view to the current visit, or start a new one.
     *
     * $rawUri is the request URI as sent (query string included): the page path
     * that goes into reports has the query string stripped, but UTM tags are
     * read from it, and they only matter for the first hit of a visit.
     */
    public static function touch(Database $db, string $path, string $rawUri = ''): void
    {
        try {
            self::initTable($db);

            $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
            $now = time();
            $day = date('Y-m-d');
            $visitor = self::visitorHash($ua, $day);

            $open = $db->query(
                "SELECT id, start_ts, hits, path FROM " . self::TABLE . "
                 WHERE visitor = ? AND last_ts >= ? ORDER BY id DESC LIMIT 1",
                [$visitor, $now - self::GAP]
            )->fetch();

            if ($open) {
                $steps = (string)$open['path'];
                $count = substr_count($steps, '|');
                if ($count <= self::MAX_STEPS) {
                    $steps .= '|' . $path;
                }

                // A second page view means the visit was not a bounce: hits > 1
                // is the whole bounce rule, so nothing else has to be tracked.
                $db->query(
                    "UPDATE " . self::TABLE . "
                     SET last_ts = ?, hits = hits + 1, exit_path = ?, path = ?
                     WHERE id = ?",
                    [$now, $path, $steps, $open['id']]
                );
                return;
            }

            $referrer = (string)($_SERVER['HTTP_REFERER'] ?? '');
            $source = 'direct';
            if ($referrer !== '') {
                $host = parse_url($referrer, PHP_URL_HOST);
                if ($host) {
                    $source = preg_replace('/^www\./', '', $host);
                }
            }

            // UTM tags: only the first hit of a visit carries the campaign.
            $utm = self::parseUtm($rawUri);

            $db->query(
                "INSERT INTO " . self::TABLE . "
                 (visitor, session_day, start_ts, last_ts, hits, entry_path, exit_path, path,
                  referrer, source, utm_source, utm_medium, utm_campaign, device, browser)
                 VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $visitor, $day, $now, $now, $path, $path, '|' . $path,
                    substr($referrer, 0, 255), $source,
                    $utm['source'], $utm['medium'], $utm['campaign'],
                    self::detectDevice($ua), self::detectBrowser($ua),
                ]
            );
        } catch (\Throwable $e) {
            error_log('VisitSession::touch: ' . $e->getMessage());
        }
    }

    /**
     * Visit-level summary for a period.
     *
     * @return array{visits:int, visitors:int, bounces:int, bounce_rate:int,
     *               avg_duration:int, pages_per_visit:float}
     */
    public static function getSummary(Database $db, int $days = 30, ?string $from = null, ?string $to = null): array
    {
        $empty = ['visits' => 0, 'visitors' => 0, 'bounces' => 0, 'bounce_rate' => 0, 'avg_duration' => 0, 'pages_per_visit' => 0.0];

        try {
            self::initTable($db);
            [$since, $until] = self::range($days, $from, $to);

            $row = $db->query(
                "SELECT COUNT(*) AS visits,
                        COUNT(DISTINCT visitor) AS visitors,
                        COALESCE(SUM(CASE WHEN hits = 1 THEN 1 ELSE 0 END), 0) AS bounces,
                        COALESCE(AVG(last_ts - start_ts), 0) AS avg_duration,
                        COALESCE(AVG(hits), 0) AS pages_per_visit,
                        COALESCE(SUM(hits), 0) AS hits
                 FROM " . self::TABLE . "
                 WHERE session_day >= ? AND session_day <= ?",
                [$since, $until]
            )->fetch();

            $visits = (int)($row['visits'] ?? 0);
            $bounces = (int)($row['bounces'] ?? 0);

            return [
                'visits' => $visits,
                'visitors' => (int)($row['visitors'] ?? 0),
                'bounces' => $bounces,
                'bounce_rate' => $visits > 0 ? (int)round($bounces * 100 / $visits) : 0,
                'avg_duration' => (int)round((float)($row['avg_duration'] ?? 0)),
                'pages_per_visit' => round((float)($row['pages_per_visit'] ?? 0), 2),
            ];
        } catch (\Throwable $e) {
            error_log('VisitSession::getSummary: ' . $e->getMessage());
            return $empty;
        }
    }

    /**
     * Top entry or exit pages.
     *
     * @return array<int, array{page_url:string, sessions:int}>
     */
    public static function getPages(Database $db, string $which = 'entry', int $days = 30, int $limit = 10): array
    {
        try {
            self::initTable($db);
            [$since, $until] = self::range($days);
            $column = $which === 'exit' ? 'exit_path' : 'entry_path';

            return $db->query(
                "SELECT {$column} AS page_url, COUNT(*) AS sessions
                 FROM " . self::TABLE . "
                 WHERE session_day >= ? AND session_day <= ?
                 GROUP BY {$column} ORDER BY sessions DESC, page_url ASC LIMIT ?",
                [$since, $until, $limit]
            )->fetchAll();
        } catch (\Throwable $e) {
            error_log('VisitSession::getPages: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Most common paths through the site.
     *
     * A path is the ordered chain of pages inside one visit, so this is the
     * cheap version of Umami's Journeys report: no per-event rows, one string
     * per visit.
     *
     * @return array<int, array{path:string, sessions:int}>
     */
    public static function getJourneys(Database $db, int $days = 30, int $limit = 10): array
    {
        try {
            self::initTable($db);
            [$since, $until] = self::range($days);

            return $db->query(
                "SELECT path, COUNT(*) AS sessions
                 FROM " . self::TABLE . "
                 WHERE session_day >= ? AND session_day <= ? AND hits > 1
                 GROUP BY path ORDER BY sessions DESC LIMIT ?",
                [$since, $until, $limit]
            )->fetchAll();
        } catch (\Throwable $e) {
            error_log('VisitSession::getJourneys: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Visitors active in the last N minutes (the realtime block).
     *
     * @return array{visitors:int, hits:int}
     */
    public static function getRealtime(Database $db, int $minutes = 30): array
    {
        try {
            self::initTable($db);
            $since = time() - $minutes * 60;

            $row = $db->query(
                "SELECT COUNT(*) AS visitors, COALESCE(SUM(hits), 0) AS hits
                 FROM " . self::TABLE . " WHERE last_ts >= ?",
                [$since]
            )->fetch();

            return [
                'visitors' => (int)($row['visitors'] ?? 0),
                'hits' => (int)($row['hits'] ?? 0),
            ];
        } catch (\Throwable $e) {
            error_log('VisitSession::getRealtime: ' . $e->getMessage());
            return ['visitors' => 0, 'hits' => 0];
        }
    }

    /**
     * Visits by day: the second line of the traffic chart.
     *
     * @return array<int, array{session_day:string, visits:int}>
     */
    public static function getDaily(Database $db, int $days = 30): array
    {
        try {
            self::initTable($db);
            [$since, $until] = self::range($days);

            return $db->query(
                "SELECT session_day, COUNT(*) AS visits FROM " . self::TABLE . "
                 WHERE session_day >= ? AND session_day <= ?
                 GROUP BY session_day ORDER BY session_day ASC",
                [$since, $until]
            )->fetchAll();
        } catch (\Throwable $e) {
            error_log('VisitSession::getDaily: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Traffic sources and campaigns for a period.
     *
     * @return array<int, array{source:string, sessions:int}>
     */
    public static function getSources(Database $db, int $days = 30, int $limit = 10): array
    {
        try {
            self::initTable($db);
            [$since, $until] = self::range($days);

            return $db->query(
                "SELECT source, COUNT(*) AS sessions FROM " . self::TABLE . "
                 WHERE session_day >= ? AND session_day <= ?
                 GROUP BY source ORDER BY sessions DESC LIMIT ?",
                [$since, $until, $limit]
            )->fetchAll();
        } catch (\Throwable $e) {
            error_log('VisitSession::getSources: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @return array<int, array{campaign:string, source:string, medium:string, sessions:int}>
     */
    public static function getCampaigns(Database $db, int $days = 30, int $limit = 10): array
    {
        try {
            self::initTable($db);
            [$since, $until] = self::range($days);

            return $db->query(
                "SELECT utm_campaign AS campaign, utm_source AS source, utm_medium AS medium,
                        COUNT(*) AS sessions
                 FROM " . self::TABLE . "
                 WHERE session_day >= ? AND session_day <= ? AND utm_campaign <> ''
                 GROUP BY utm_campaign, utm_source, utm_medium
                 ORDER BY sessions DESC LIMIT ?",
                [$since, $until, $limit]
            )->fetchAll();
        } catch (\Throwable $e) {
            error_log('VisitSession::getCampaigns: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Delete old visits at most once a day.
     */
    public static function cleanupIfDue(Database $db, int $days): void
    {
        try {
            if ($days < 7) {
                $days = 7;
            }
            $today = date('Y-m-d');
            $row = $db->query(
                "SELECT setting_value FROM system_settings WHERE setting_key = 'stats_sessions_cleanup'"
            )->fetch();
            if ($row && (string)$row['setting_value'] === $today) {
                return;
            }

            $cutoff = date('Y-m-d', strtotime("-{$days} days"));
            $db->exec("DELETE FROM " . self::TABLE . " WHERE session_day < '{$cutoff}'");

            $db->query(
                "INSERT INTO system_settings (setting_key, setting_value, setting_type)
                 VALUES ('stats_sessions_cleanup', ?, 'string')
                 ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value,
                 updated_at = CURRENT_TIMESTAMP",
                [$today]
            );
        } catch (\Throwable $e) {
            error_log('VisitSession::cleanupIfDue: ' . $e->getMessage());
        }
    }

    // ── Private ────────────────────────────────────────────

    /**
     * Visitor hash: same person, same day, same hash; tomorrow it is different.
     * The day inside the salt is what makes the identifier rotate.
     */
    private static function visitorHash(string $ua, string $day): string
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $salt = defined('SITE_TITLE_SALT') ? SITE_TITLE_SALT : 'apidcms';

        return substr(hash('sha256', $ip . '|' . $ua . '|' . $salt . '|' . $day), 0, 24);
    }

    /**
     * @return array{source:string, medium:string, campaign:string}
     */
    private static function parseUtm(string $rawUri): array
    {
        $utm = ['source' => '', 'medium' => '', 'campaign' => ''];
        $query = parse_url($rawUri, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return $utm;
        }

        parse_str($query, $params);
        foreach (['source', 'medium', 'campaign'] as $key) {
            $value = $params['utm_' . $key] ?? '';
            if (is_string($value) && $value !== '') {
                $utm[$key] = mb_substr(preg_replace('/[^\p{L}\p{N}._\- ]/u', '', $value), 0, 64);
            }
        }

        return $utm;
    }

    private static function detectDevice(string $ua): string
    {
        $ua = strtolower($ua);
        if (strpos($ua, 'mobile') !== false || strpos($ua, 'android') !== false || strpos($ua, 'iphone') !== false) {
            return 'mobile';
        }
        if (strpos($ua, 'tablet') !== false || strpos($ua, 'ipad') !== false) {
            return 'tablet';
        }
        return 'desktop';
    }

    private static function detectBrowser(string $ua): string
    {
        $ua = strtolower($ua);
        if (strpos($ua, 'firefox') !== false) return 'firefox';
        if (strpos($ua, 'edg') !== false) return 'edge';
        if (strpos($ua, 'chrome') !== false) return 'chrome';
        if (strpos($ua, 'safari') !== false) return 'safari';
        if (strpos($ua, 'opera') !== false) return 'opera';
        if (strpos($ua, 'yandex') !== false) return 'yandex';
        return 'other';
    }

    /**
     * @return array{0:string, 1:string} [since, until] as Y-m-d
     */
    private static function range(int $days, ?string $from = null, ?string $to = null): array
    {
        if ($from !== null && $to !== null) {
            return [$from, $to];
        }
        return [date('Y-m-d', strtotime('-' . max(1, $days) . ' days')), date('Y-m-d')];
    }
}
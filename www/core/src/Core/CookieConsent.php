<?php
/**
 * CookieConsent — server-side journal of cookie/analytics decisions.
 *
 * Why this exists: a decision kept only in localStorage is not evidence.
 * Art. 9(5) of 152-FZ obliges the operator to prove that consent was given,
 * so the decision must be recorded on the server the moment the visitor
 * clicks a button in the banner.
 *
 * What is stored: timestamp, decision, banner version, a salted hash of the
 * IP address, the user agent and the page path. The raw IP is never written:
 * the operator needs to prove that a decision happened on a device, not to
 * identify the person, and a hash does the first without the second.
 *
 * Usage:
 *   CookieConsent::initTable($db);                     // on every hit
 *   CookieConsent::record($db, 'analytics', $version); // from the banner
 *   CookieConsent::getStats($db, 30);                  // accepts/rejects
 *   CookieConsent::getRecent($db, 50);                 // last decisions
 */

namespace Core;

class CookieConsent
{
    public const TABLE = 'cookie_consent_log';

    /**
     * Decisions the banner is allowed to send. Anything else is ignored so
     * that a crafted POST cannot fill the journal with arbitrary text.
     */
    public const DECISIONS = ['analytics', 'necessary'];

    /**
     * Create the journal table if it is missing.
     */
    public static function initTable(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS cookie_consent_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                created_at TEXT NOT NULL,
                decision TEXT NOT NULL,
                version TEXT NOT NULL DEFAULT '',
                ip_hash TEXT DEFAULT '',
                user_agent TEXT DEFAULT '',
                page_path TEXT DEFAULT ''
            )
        ");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_cookie_consent_created ON cookie_consent_log(created_at)");
    }

    /**
     * Append one decision. Returns true when the row was written.
     *
     * $decision is 'analytics' (visitor allowed Metrika and analytics cookies)
     * or 'necessary' (visitor refused everything except technical cookies).
     */
    public static function record(Database $db, string $decision, string $version, string $pagePath = ''): bool
    {
        if (!in_array($decision, self::DECISIONS, true)) {
            return false;
        }

        try {
            self::initTable($db);

            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            $salt = defined('SITE_TITLE_SALT') ? SITE_TITLE_SALT : 'apidcms';
            $ipHash = $ip === '' ? '' : substr(hash('sha256', $ip . '|' . $salt), 0, 32);

            $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
            $pagePath = substr($pagePath, 0, 255);

            $db->query(
                "INSERT INTO cookie_consent_log (created_at, decision, version, ip_hash, user_agent, page_path)
                 VALUES (?, ?, ?, ?, ?, ?)",
                [gmdate('Y-m-d H:i:s'), $decision, $version, $ipHash, $ua, $pagePath]
            );

            return true;
        } catch (\Throwable $e) {
            error_log('CookieConsent::record: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Counts for the admin dashboard.
     *
     * @return array{accept:int, reject:int, total:int, accept_share:int}
     */
    public static function getStats(Database $db, int $days = 30): array
    {
        $empty = ['accept' => 0, 'reject' => 0, 'total' => 0, 'accept_share' => 0];

        try {
            self::initTable($db);
            $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
            $rows = $db->query(
                "SELECT decision, COUNT(*) AS c FROM cookie_consent_log WHERE created_at >= ? GROUP BY decision",
                [$since]
            )->fetchAll();

            $stats = $empty;
            foreach ($rows as $row) {
                $count = (int)$row['c'];
                if ($row['decision'] === 'analytics') {
                    $stats['accept'] = $count;
                } elseif ($row['decision'] === 'necessary') {
                    $stats['reject'] = $count;
                }
            }
            $stats['total'] = $stats['accept'] + $stats['reject'];
            $stats['accept_share'] = $stats['total'] > 0
                ? (int)round($stats['accept'] * 100 / $stats['total'])
                : 0;

            return $stats;
        } catch (\Throwable $e) {
            error_log('CookieConsent::getStats: ' . $e->getMessage());
            return $empty;
        }
    }

    /**
     * Last decisions, newest first.
     *
     * @return array<int, array{created_at:string, decision:string, version:string, ip_hash:string, user_agent:string, page_path:string}>
     */
    public static function getRecent(Database $db, int $limit = 50): array
    {
        try {
            self::initTable($db);
            $limit = max(1, min($limit, 500));

            return $db->query(
                "SELECT created_at, decision, version, ip_hash, user_agent, page_path
                 FROM cookie_consent_log ORDER BY id DESC LIMIT {$limit}"
            )->fetchAll();
        } catch (\Throwable $e) {
            error_log('CookieConsent::getRecent: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Delete rows older than N days, at most once per calendar day.
     *
     * The journal is evidence, so the default retention is deliberately long
     * (see stats_consent_retention_days in the admin settings).
     */
    public static function cleanupIfDue(Database $db, int $days): void
    {
        try {
            if ($days < 30) {
                $days = 30;
            }
            $today = gmdate('Y-m-d');
            $row = $db->query(
                "SELECT setting_value FROM system_settings WHERE setting_key = 'consent_last_cleanup'"
            )->fetch();
            if ($row && (string)$row['setting_value'] === $today) {
                return;
            }

            $cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
            $db->exec("DELETE FROM cookie_consent_log WHERE created_at < '{$cutoff}'");

            $db->query(
                "INSERT INTO system_settings (setting_key, setting_value, setting_type)
                 VALUES ('consent_last_cleanup', ?, 'string')
                 ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value,
                 updated_at = CURRENT_TIMESTAMP",
                [$today]
            );
        } catch (\Throwable $e) {
            error_log('CookieConsent::cleanupIfDue: ' . $e->getMessage());
        }
    }
}
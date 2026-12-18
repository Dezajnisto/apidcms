<?php
/**
 * StatsController — дашборд статистики посещений
 */

namespace Admin;

class StatsController extends BaseController
{
    public function index()
    {
        $days = (int)($_GET['days'] ?? 30);
        $days = in_array($days, [1, 7, 14, 30]) ? $days : 30;

        try {
            $summary = \Core\VisitStats::getSummary($this->db, $days);
            $top = \Core\VisitStats::getTop($this->db, $days, 20);
            $daily = \Core\VisitStats::getDaily($this->db, $days);
        } catch (\Throwable $e) {
            $summary = ['total_hits' => 0, 'total_unique' => 0, 'top_referrers' => [], 'peak_hours' => [], 'device_split' => [], 'top_browsers' => [], 'weekday_split' => [], 'status_codes' => []];
            $top = [];
            $daily = [];
        }

        // Cookie consent journal: proof of consent (152-FZ, art. 9 part 5).
        // Independent from VisitStats: it exists even when visit stats are off.
        try {
            $consent = \Core\CookieConsent::getStats($this->db, $days);
            $consentRecent = \Core\CookieConsent::getRecent($this->db, 15);
        } catch (\Throwable $e) {
            $consent = ['accept' => 0, 'reject' => 0, 'total' => 0, 'accept_share' => 0];
            $consentRecent = [];
        }

        // Максимум для графика
        $maxDaily = 1;
        foreach ($daily as $d) {
            if ((int)$d['hits'] > $maxDaily) $maxDaily = (int)$d['hits'];
        }

        // Имена дней недели
        $dayNames = ['', $this->lang->t('stats.day_mon'), $this->lang->t('stats.day_tue'), $this->lang->t('stats.day_wed'), $this->lang->t('stats.day_thu'), $this->lang->t('stats.day_fri'), $this->lang->t('stats.day_sat'), $this->lang->t('stats.day_sun')];

        $this->render('stats/index', [
            'title' => $this->lang->t('stats.visit_stats'),
            'days' => $days,
            'summary' => $summary,
            'top' => $top,
            'daily' => $daily,
            'max_daily' => $maxDaily,
            'day_names' => $dayNames,
            'consent' => $consent,
            'consent_recent' => $consentRecent,
        ]);
    }
}

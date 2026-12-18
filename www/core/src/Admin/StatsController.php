<?php
/**
 * StatsController — дашборд статистики посещений
 *
 * Два набора данных:
 *   - visit_stats (агрегаты просмотров: хиты, источники, устройства, коды ответов);
 *   - visit_session / visit_event (визиты и события без cookie).
 * Первый нужен для разреза по страницам и часов, второй — для отказов, времени,
 * страниц входа/выхода и путей. Расхождение цифр между ними нормально: в stats
 * попадают и одиночные просмотры, которые визитом не стали.
 */

namespace Admin;

class StatsController extends BaseController
{
    public function index()
    {
        $days = (int)($_GET['days'] ?? 30);
        $days = in_array($days, [1, 7, 14, 30], true) ? $days : 30;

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

        // Visits, events, errors and the previous period for deltas.
        try {
            $sessions = \Core\VisitSession::getSummary($this->db, $days);
            $entryPages = \Core\VisitSession::getPages($this->db, 'entry', $days, 10);
            $exitPages = \Core\VisitSession::getPages($this->db, 'exit', $days, 10);
            $journeys = \Core\VisitSession::getJourneys($this->db, $days, 10);
            $sources = \Core\VisitSession::getSources($this->db, $days, 8);
            $campaigns = \Core\VisitSession::getCampaigns($this->db, $days, 8);
            $realtime = \Core\VisitSession::getRealtime($this->db, 30);
            $visitsDaily = \Core\VisitSession::getDaily($this->db, $days);
            $events = \Core\VisitEvent::getTop($this->db, $days, 10);
            $eventsTotal = \Core\VisitEvent::getTotal($this->db, $days);
            $eventPages = \Core\VisitEvent::getPages($this->db, $days, 8);
            $errors = \Core\VisitStats::getErrors($this->db, $days, 15);
        } catch (\Throwable $e) {
            $sessions = ['visits' => 0, 'visitors' => 0, 'bounces' => 0, 'bounce_rate' => 0, 'avg_duration' => 0, 'pages_per_visit' => 0];
            $entryPages = $exitPages = $journeys = $sources = $campaigns = $events = $eventPages = $errors = [];
            $visitsDaily = [];
            $realtime = ['visitors' => 0, 'hits' => 0];
            $eventsTotal = 0;
        }

        $previous = $this->previousPeriod($days);

        // Максимум для графика: две серии, поэтому общий масштаб.
        $maxDaily = 1;
        foreach ($daily as $d) {
            if ((int)$d['hits'] > $maxDaily) $maxDaily = (int)$d['hits'];
        }
        foreach ($visitsDaily as $d) {
            if ((int)$d['visits'] > $maxDaily) $maxDaily = (int)$d['visits'];
        }
        $visitsByDay = [];
        foreach ($visitsDaily as $row) {
            $visitsByDay[$row['session_day']] = (int)$row['visits'];
        }

        // Имена дней недели
        $dayNames = ['', $this->lang->t('stats.day_mon'), $this->lang->t('stats.day_tue'), $this->lang->t('stats.day_wed'), $this->lang->t('stats.day_thu'), $this->lang->t('stats.day_fri'), $this->lang->t('stats.day_sat'), $this->lang->t('stats.day_sun')];

        $this->render('stats/index', [
            'title' => $this->lang->t('stats.visit_stats'),
            'days' => $days,
            'summary' => $summary,
            'top' => $top,
            'daily' => $daily,
            'visits_by_day' => $visitsByDay,
            'max_daily' => $maxDaily,
            'day_names' => $dayNames,
            'consent' => $consent,
            'consent_recent' => $consentRecent,
            'sessions' => $sessions,
            'entry_pages' => $entryPages,
            'exit_pages' => $exitPages,
            'journeys' => $journeys,
            'sources' => $sources,
            'campaigns' => $campaigns,
            'realtime' => $realtime,
            'events' => $events,
            'events_total' => $eventsTotal,
            'event_pages' => $eventPages,
            'errors' => $errors,
            'errors_total' => array_sum(array_column($errors, 'hits')),
            'first_day' => $daily ? $daily[0]['visit_date'] : '',
            'last_day' => $daily ? $daily[count($daily) - 1]['visit_date'] : '',
            'previous' => $previous,
        ]);
    }

    /**
     * Выгрузка дашборда в CSV: топ страниц, визиты по дням, вход/выход, события, 404.
     */
    public function export()
    {
        $days = (int)($_GET['days'] ?? 30);
        $days = in_array($days, [1, 7, 14, 30], true) ? $days : 30;

        $rows = [];
        $rows[] = ['section', 'key', 'value'];

        try {
            foreach (\Core\VisitStats::getTop($this->db, $days, 200) as $row) {
                $rows[] = ['page', $row['page_url'], (int)$row['hit_count']];
            }
            foreach (\Core\VisitStats::getDaily($this->db, $days) as $row) {
                $rows[] = ['hits_by_day', $row['visit_date'], (int)$row['hits']];
            }
            $sessions = \Core\VisitSession::getSummary($this->db, $days);
            $rows[] = ['visits_total', 'visits', $sessions['visits']];
            $rows[] = ['visits_total', 'visitors', $sessions['visitors']];
            $rows[] = ['visits_total', 'bounce_rate_percent', $sessions['bounce_rate']];
            $rows[] = ['visits_total', 'avg_duration_seconds', $sessions['avg_duration']];
            $rows[] = ['visits_total', 'pages_per_visit', $sessions['pages_per_visit']];
            foreach (\Core\VisitSession::getPages($this->db, 'entry', $days, 100) as $row) {
                $rows[] = ['entry_page', $row['page_url'], (int)$row['sessions']];
            }
            foreach (\Core\VisitSession::getPages($this->db, 'exit', $days, 100) as $row) {
                $rows[] = ['exit_page', $row['page_url'], (int)$row['sessions']];
            }
            foreach (\Core\VisitSession::getSources($this->db, $days, 100) as $row) {
                $rows[] = ['source', $row['source'], (int)$row['sessions']];
            }
            foreach (\Core\VisitSession::getCampaigns($this->db, $days, 100) as $row) {
                $rows[] = ['campaign', $row['utm_campaign'] ?? $row['campaign'] ?? '', (int)$row['sessions']];
            }
            foreach (\Core\VisitEvent::getTop($this->db, $days, 100) as $row) {
                $rows[] = ['event', $row['event_name'], (int)$row['hits']];
            }
            foreach (\Core\VisitStats::getErrors($this->db, $days, 200) as $row) {
                $rows[] = ['error_404', $row['page_url'], (int)$row['hits']];
            }
            $consent = \Core\CookieConsent::getStats($this->db, $days);
            $rows[] = ['cookie_consent', 'accepted', $consent['accept']];
            $rows[] = ['cookie_consent', 'refused', $consent['reject']];
        } catch (\Throwable $e) {
            $rows[] = ['error', $e->getMessage(), ''];
        }

        $filename = 'stats-' . date('Y-m-d') . '-' . $days . 'd.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');

        $out = fopen('php://output', 'w');
        // BOM: иначе Excel открывает кириллицу в CSV как мусор.
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            // PHP 8.4 deprecates the default $escape argument; an empty escape
            // string keeps quotes intact and writes exactly what we pass.
            fputcsv($out, $row, ';', '"', '');
        }
        fclose($out);
        exit;
    }

    /**
     * Показатели за такой же период до текущего: для дельты на карточках.
     *
     * @return array{hits:int, visits:int, visitors:int, events:int, errors:int, bounce_rate:int}
     */
    private function previousPeriod(int $days): array
    {
        $from = date('Y-m-d', strtotime('-' . ($days * 2) . ' days'));
        $to = date('Y-m-d', strtotime('-' . ($days + 1) . ' days'));

        try {
            $sessions = \Core\VisitSession::getSummary($this->db, $days, $from, $to);
            $hits = \Core\VisitStats::getHitsRange($this->db, $from, $to);
            $errors = \Core\VisitStats::getErrorsTotal($this->db, $from, $to);
            // Events have no explicit range helper yet: the difference of two
            // cumulative windows gives the same number in one go.
            $events = \Core\VisitEvent::getTotal($this->db, $days * 2) - \Core\VisitEvent::getTotal($this->db, $days);
        } catch (\Throwable $e) {
            $hits = $events = $errors = 0;
            $sessions = ['visits' => 0, 'visitors' => 0, 'bounce_rate' => 0];
        }

        return [
            'from' => $from,
            'to' => $to,
            'hits' => (int)$hits,
            'visits' => (int)($sessions['visits'] ?? 0),
            'visitors' => (int)($sessions['visitors'] ?? 0),
            'events' => (int)max(0, $events),
            'errors' => (int)max(0, $errors),
            'bounce_rate' => (int)($sessions['bounce_rate'] ?? 0),
        ];
    }
}
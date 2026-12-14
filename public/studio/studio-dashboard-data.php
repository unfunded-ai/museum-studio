<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');

$user = require_auth();
$studioId = (int) $user['studio_id'];
$currency = (string) $user['currency_code'];
$currentYear = (int) studio_format_date('Y',time(),$studioId);
$year = (int) ($_GET['year'] ?? $currentYear);
if ($year < 2000 || $year > $currentYear + 1) {
    $year = $currentYear;
}

try {
    // UTC studios retain database aggregation; other zones need DST-aware civil dates.
    if(studio_timezone($studioId)->getName()!=='UTC'){
    echo json_encode(studio_today_sales(studio_today_sale_rows($studioId),$year,$currentYear,$currency,$studioId)+['number_style'=>studio_number_style($studioId),'chart_symbol'=>studio_currency_short_symbol($currency)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return;
    }
    $pdo = db();

    $months = [];
    $labels = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec'];
    for ($month = 1; $month <= 12; $month++) {
        $months[$month] = [
            'month' => $month,
            'label' => $labels[$month],
            'painting' => ['value_minor' => 0, 'count' => 0],
            'sculpture' => ['value_minor' => 0, 'count' => 0],
            'other' => ['value_minor' => 0, 'count' => 0],
        ];
    }

    $sales = $pdo->prepare(
        "SELECT MONTH(COALESCE(s.sold_on, DATE(s.created_at))) sale_month,
                LOWER(TRIM(a.category)) category,
                COALESCE(SUM(CAST(s.artwork_minor AS SIGNED)), 0) value_minor,
                COUNT(*) work_count
           FROM sales s
           JOIN artworks a ON a.id = s.artwork_id AND a.studio_id = s.studio_id
          WHERE s.studio_id = :studio_id
            AND s.status = 'paid'
            AND (s.refunded_minor = 0 OR s.refunded_minor < (s.artwork_minor+s.shipping_minor+s.tax_minor))
            AND YEAR(COALESCE(s.sold_on, DATE(s.created_at))) = :sale_year
          GROUP BY sale_month, category
          ORDER BY sale_month, category"
    );
    $sales->execute(['studio_id' => $studioId, 'sale_year' => $year]);
    foreach ($sales->fetchAll() as $row) {
        $month = (int) ($row['sale_month'] ?? 0);
        if ($month < 1 || $month > 12) {
            continue;
        }
        $category = match ((string) ($row['category'] ?? '')) {
            'painting' => 'painting',
            'sculpture' => 'sculpture',
            default => 'other',
        };
        $months[$month][$category]['value_minor'] += (int) ($row['value_minor'] ?? 0);
        $months[$month][$category]['count'] += (int) ($row['work_count'] ?? 0);
    }

    $yearTotals = $pdo->prepare(
        "SELECT COALESCE(SUM(CAST(artwork_minor AS SIGNED)), 0) artwork_sales_minor,
                COALESCE(SUM(CAST(fee_minor AS SIGNED)), 0) fees_minor,
                COALESCE(SUM(CAST(refunded_minor AS SIGNED)), 0) refunds_minor,
                COUNT(*) paid_sales
           FROM sales
          WHERE studio_id = :studio_id
            AND status = 'paid'
            AND (refunded_minor = 0 OR refunded_minor < (artwork_minor+shipping_minor+tax_minor))
            AND YEAR(COALESCE(sold_on, DATE(created_at))) = :sale_year"
    );
    $yearTotals->execute(['studio_id' => $studioId, 'sale_year' => $year]);
    $totals = $yearTotals->fetch() ?: [];

    $pending = $pdo->prepare(
        "SELECT COALESCE(SUM(CAST(artwork_minor AS SIGNED) + CAST(shipping_minor AS SIGNED) + CAST(tax_minor AS SIGNED)), 0)
           FROM sales
          WHERE studio_id = :studio_id
            AND status = 'unpaid'"
    );
    $pending->execute(['studio_id' => $studioId]);
    $pendingMinor = (int) $pending->fetchColumn();

    $availableYears = $pdo->prepare(
        "SELECT DISTINCT YEAR(COALESCE(sold_on, DATE(created_at))) sale_year
           FROM sales
          WHERE studio_id = :studio_id
            AND status = 'paid'
            AND (refunded_minor = 0 OR refunded_minor < (artwork_minor+shipping_minor+tax_minor))
          ORDER BY sale_year DESC"
    );
    $availableYears->execute(['studio_id' => $studioId]);
    $years = array_values(array_unique(array_map('intval', array_column($availableYears->fetchAll(), 'sale_year'))));
    foreach ([$currentYear, $currentYear - 1, $currentYear - 2] as $candidate) {
        if ($candidate >= 2000 && !in_array($candidate, $years, true)) {
            $years[] = $candidate;
        }
    }
    rsort($years, SORT_NUMERIC);

    $artworkSalesMinor = (int) ($totals['artwork_sales_minor'] ?? 0);
    $feesMinor = (int) ($totals['fees_minor'] ?? 0);

    echo json_encode([
        'year' => $year,
        'currency' => $currency,
        'number_style' => studio_number_style($studioId),
        'chart_symbol' => studio_currency_short_symbol($currency),
        'years' => $years,
        'months' => array_values($months),
        'money' => [
            'artwork_sales_minor' => $artworkSalesMinor,
            'pending_minor' => $pendingMinor,
            'fees_minor' => $feesMinor,
            'refunds_minor' => (int)($totals['refunds_minor']??0),
            'after_fees_minor' => max(0, $artworkSalesMinor - $feesMinor - (int)($totals['refunds_minor']??0)),
            'paid_sales' => (int) ($totals['paid_sales'] ?? 0),
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    error_log('Studio dashboard data error: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode([
        'error' => 'dashboard_data_unavailable',
        'message' => 'The studio figures could not be read just now.',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

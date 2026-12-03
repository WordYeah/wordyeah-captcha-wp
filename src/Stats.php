<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * Real 7-day rolling verification statistics stored in wp_options.
 */
final class Stats
{
    public const OPTION_KEY = 'wordyeah_captcha_stats_7d';

    public const METRICS = [
        'verified',
        'rejected',
        'honeypot_blocked',
        'timing_blocked',
        'degraded',
    ];

    public static function record(string $metric, ?string $dateYmd = null): void
    {
        if (!in_array($metric, self::METRICS, true) || !function_exists('get_option') || !function_exists('update_option')) {
            return;
        }

        $today = $dateYmd !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd) === 1
            ? $dateYmd
            : gmdate('Y-m-d');

        $raw     = get_option(self::OPTION_KEY, []);
        $buckets = is_array($raw) ? $raw : [];

        if (!isset($buckets[$today]) || !is_array($buckets[$today])) {
            $buckets[$today] = self::emptyBucket();
        }

        $buckets[$today][$metric] = (int) ($buckets[$today][$metric] ?? 0) + 1;
        $buckets                  = self::prune($buckets, $today);

        update_option(self::OPTION_KEY, $buckets, false);
    }

    /**
     * @return array{days: array<int, array<string, mixed>>, totals: array<string, int>, has_data: bool}
     */
    public static function get7d(?string $todayYmd = null): array
    {
        $today = $todayYmd !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $todayYmd) === 1
            ? $todayYmd
            : gmdate('Y-m-d');

        $raw     = function_exists('get_option') ? get_option(self::OPTION_KEY, []) : [];
        $buckets = is_array($raw) ? self::prune($raw, $today) : [];

        $totals  = self::emptyBucket();
        $days    = [];
        $hasData = false;

        $baseTs = strtotime($today . ' 00:00:00 UTC');
        if ($baseTs === false) {
            $baseTs = time();
        }

        for ($i = 6; $i >= 0; $i--) {
            $date = gmdate('Y-m-d', $baseTs - ($i * 86400));
            $row  = self::emptyBucket();
            if (isset($buckets[$date]) && is_array($buckets[$date])) {
                foreach (self::METRICS as $metric) {
                    $count        = max(0, (int) ($buckets[$date][$metric] ?? 0));
                    $row[$metric] = $count;
                    $totals[$metric] += $count;
                    if ($count > 0) {
                        $hasData = true;
                    }
                }
            }
            $row['date'] = $date;
            $days[]      = $row;
        }

        return [
            'days'     => $days,
            'totals'   => $totals,
            'has_data' => $hasData,
        ];
    }

    public static function reset(): void
    {
        if (function_exists('update_option')) {
            update_option(self::OPTION_KEY, [], false);
        }
    }

    /**
     * @return array<string, int>
     */
    private static function emptyBucket(): array
    {
        $bucket = [];
        foreach (self::METRICS as $metric) {
            $bucket[$metric] = 0;
        }
        return $bucket;
    }

    /**
     * @param array<string, mixed> $buckets
     * @return array<string, array<string, int>>
     */
    private static function prune(array $buckets, string $today): array
    {
        $baseTs = strtotime($today . ' 00:00:00 UTC');
        if ($baseTs === false) {
            return [];
        }

        $minDate = gmdate('Y-m-d', $baseTs - (6 * 86400));
        $kept    = [];

        foreach ($buckets as $date => $values) {
            if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || !is_array($values)) {
                continue;
            }
            if ($date < $minDate || $date > $today) {
                continue;
            }
            $row = self::emptyBucket();
            foreach (self::METRICS as $metric) {
                $row[$metric] = max(0, (int) ($values[$metric] ?? 0));
            }
            $kept[$date] = $row;
        }

        ksort($kept);
        return $kept;
    }
}

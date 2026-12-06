<?php

namespace app\service;

use think\facade\Cache;
use app\lib\CertHelper;

final class CertificateRenewalSchedule
{
    /** Return [due, replacement certificate ID]. A past suggested window is due immediately. */
    public static function decide(array $row, bool $enabled, int $days, int $now, int &$budget): array
    {
        $expiry = strtotime($row['expiretime']);
        $fallback = [$expiry <= $now + $days * 86400, null];
        if (!$enabled || !$row['aid'] || !$row['fullchain'] || $expiry <= $now) return $fallback;
        if (!in_array($row['type'], ['letsencrypt','google','litessl','zerossl','customacme'], true)) return $fallback;
        $key = 'cert_ari_' . hash('sha256', $row['id'] . ':' . $row['aid'] . ':' . $row['fullchain']);
        $state = Cache::get($key) ?: [];
        // If fixed-day renewal is already due, do not take that fallback without first checking the CA.
        $mustCheck = !$state && $fallback[0];
        if (($state['refresh'] ?? 0) <= $now && ($budget > 0 || $mustCheck)) {
            --$budget;
            try {
                $ca = CertHelper::getModel($row['aid']);
                if (!$ca) throw new \RuntimeException('CA account unavailable');
                $response = $ca->renewalInfo($row['fullchain']);
                $state = self::fromWindow($response, $key, $expiry, $now);
            } catch (\Throwable $e) {
                // Preserve a previously validated window for this same certificate on transient failures.
                $state['refresh'] = $now + 3600;
                error_log('Certificate ' . $row['id'] . ': ARI unavailable; retry in one hour');
            }
            Cache::set($key, $state, max(1, $expiry - $now));
        }
        return isset($state['at']) ? [$now >= $state['at'], $state['id']] : $fallback;
    }

    public static function fromWindow(array $response, string $seed, int $expiry, int $now): array
    {
        $start = $response['suggestedWindow']['start'] ?? null;
        $end = $response['suggestedWindow']['end'] ?? null;
        if (!is_int($start) || !is_int($end) || $start >= $end || $start >= $expiry || empty($response['certId'])) {
            throw new \UnexpectedValueException('No usable ARI renewal window');
        }
        $end = min($expiry, $end);
        // Rechecking or restarting must not move the selected instant within an unchanged window.
        $fraction = hexdec(substr(hash('sha256', $seed . ':' . $start . ':' . $end), 0, 12)) / 281474976710656;
        $at = $start + (int)floor(($end - $start) * $fraction);
        $retry = (string)($response['retryAfter'] ?? '');
        $seconds = ctype_digit($retry) ? (int)$retry : (($date = strtotime($retry)) !== false ? $date - $now : 21600);
        return ['at' => $at, 'id' => $response['certId'], 'refresh' => $now + max(60, min(86400, $seconds))];
    }
}

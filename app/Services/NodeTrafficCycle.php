<?php

namespace App\Services;

use App\Models\Server;
use App\Support\TrafficCalendar;
use Carbon\CarbonImmutable;

final class NodeTrafficCycle
{
    public const MANUAL = 0;
    public const DAILY = -1;

    public static function start(int $day, CarbonImmutable $now): int
    {
        $today = $now->startOfDay();
        if ($day === self::DAILY) {
            return $today->timestamp;
        }
        // Always use the configured day again after a short month.
        $month = $today->startOfMonth();
        if ($today->day < min($day, $today->daysInMonth)) {
            $month = $month->subMonth();
        }
        return $month->day(min($day, $month->daysInMonth))->timestamp;
    }

    public static function configure(Server $server): void
    {
        if ($server->isDirty('traffic_reset_day') && $server->traffic_reset_day !== self::MANUAL) {
            // Changing the schedule must not zero the current counter.
            $server->traffic_cycle_start = max((int) $server->traffic_cycle_start,
                self::start($server->traffic_reset_day, TrafficCalendar::now()));
        }
    }

    public static function resetDue(): int
    {
        $count = 0;
        $now = TrafficCalendar::now();
        $days = Server::where('traffic_reset_day', '!=', self::MANUAL)->distinct()->pluck('traffic_reset_day');
        foreach ($days as $day) {
            $start = self::start($day, $now);
            $count += Server::where('traffic_reset_day', $day)
                ->where('traffic_cycle_start', '<', $start)
                ->update(['u' => 0, 'd' => 0, 'traffic_cycle_start' => $start]);
        }
        return $count;
    }

    // Called under the same transaction as the historical traffic increment.
    public static function add(int $id, int $u, int $d, ?int $reportedAt): void
    {
        $server = Server::whereKey($id)->lockForUpdate()->first(['id', 'u', 'd', 'traffic_reset_day', 'traffic_cycle_start']);
        if (!$server) {
            return;
        }
        $now = TrafficCalendar::now();
        if ($server->traffic_reset_day !== self::MANUAL) {
            $start = self::start($server->traffic_reset_day, $now);
            if ($start > $server->traffic_cycle_start) {
                $server->traffic_cycle_start = $start;
                $server->u = $server->d = 0;
            }
        }
        if (($reportedAt ?? $now->timestamp) >= $server->traffic_cycle_start) {
            $server->u += $u;
            $server->d += $d;
        }
        if ($server->isDirty()) {
            $server->saveOrFail();
        }
    }
}

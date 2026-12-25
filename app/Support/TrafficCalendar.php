<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class TrafficCalendar
{
    public static function now(?int $timestamp = null): CarbonImmutable
    {
        $zone = config('app.traffic_timezone');
        return $timestamp === null
            ? CarbonImmutable::now($zone)
            : CarbonImmutable::createFromTimestamp($timestamp, $zone);
    }

    public static function bucket(?int $timestamp, string $type): int
    {
        $date = self::now($timestamp);
        return ($type === 'm' ? $date->startOfMonth() : $date->startOfDay())->timestamp;
    }

    /** The day with this date, as [start, end). */
    public static function day(string $date): array
    {
        $start = CarbonImmutable::parse($date, config('app.traffic_timezone'))->startOfDay();
        return [$start->timestamp, $start->addDay()->startOfDay()->timestamp];
    }

    /** Half-open ranges [start, end). Calendar days may have 23 or 25 hours. */
    public static function range(Request $request): array
    {
        $params = $request->validate([
            'period' => 'sometimes|in:today,last7days,last30days,custom',
            'start_date' => 'required_if:period,custom|date_format:Y-m-d',
            'end_date' => 'required_if:period,custom|date_format:Y-m-d|after_or_equal:start_date',
            'start_time' => 'required_with:end_time|integer|min:1000000000|max:9999999999',
            'end_time' => 'required_with:start_time|integer|min:1000000000|max:9999999999|gt:start_time',
        ]);
        if (!isset($params['period']) && isset($params['start_time'], $params['end_time'])) {
            $start = self::now((int) $params['start_time']);
            $end = self::now((int) $params['end_time']);
        } elseif (($params['period'] ?? null) === 'custom') {
            $start = CarbonImmutable::parse($params['start_date'], config('app.traffic_timezone'))->startOfDay();
            $end = CarbonImmutable::parse($params['end_date'], config('app.traffic_timezone'))->addDay()->startOfDay();
        } else {
            $days = match ($params['period'] ?? 'last7days') {
                'today' => 1, 'last30days' => 30, default => 7,
            };
            $end = self::now()->startOfDay()->addDay();
            $start = $end->subDays($days);
        }
        $previous = $start->subDays(max(1, (int) round($start->diffInDays($end))));
        return [$start->timestamp, $end->timestamp, $previous->timestamp];
    }
}

<?php

namespace App\Services;

use App\Support\TrafficCalendar;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class TrafficUsage
{
    public const TABLE = 'v2_stat_user_server';

    public static function record(array $server, array $reports, int $day): void
    {
        $rows = [];
        foreach ($reports as $id => [$upload, $download]) {
            if (!$upload && !$download) {
                continue;
            }
            $rows[] = [
                'user_id' => (int) $id, 'server_id' => (int) $server['id'],
                'record_at' => $day, 'server_rate' => $server['rate'],
                'raw_u' => $upload, 'raw_d' => $download,
                'u' => (int) ($upload * $server['rate']), 'd' => (int) ($download * $server['rate']),
            ];
        }

        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $updates = [];
        foreach (['raw_u', 'raw_d', 'u', 'd'] as $key) {
            $updates[$key] = DB::raw($mysql ? "$key + VALUES($key)" : self::TABLE . ".$key + excluded.$key");
        }
        foreach (array_chunk($rows, 100) as $batch) {
            DB::table(self::TABLE)->upsert($batch, ['user_id', 'record_at', 'server_id', 'server_rate'], $updates);
        }
    }

    public static function logs(int $userId, int $since = 0): Builder
    {
        $details = DB::table(self::TABLE . ' as t')
            ->where('t.user_id', $userId)->where('t.record_at', '>=', $since);
        $accounted = (clone $details)
            ->selectRaw('t.record_at, t.server_rate, SUM(t.u) as u, SUM(t.d) as d')
            ->groupBy('t.record_at', 't.server_rate');

        // A rollout can split a single day/rate between old workers and new ones.
        // Keep only the unattributed portion of each original total.
        $legacy = DB::table('v2_stat_user as s')
            ->leftJoinSub($accounted, 'a', fn ($join) => $join->on('a.record_at', '=', 's.record_at')
                ->on('a.server_rate', '=', 's.server_rate'))
            ->where('s.user_id', $userId)->where('s.record_type', 'd')->where('s.record_at', '>=', $since)
            ->where(fn ($q) => $q->whereNull('a.record_at')->orWhereColumn('s.u', '>', 'a.u')
                ->orWhereColumn('s.d', '>', 'a.d'))
            ->selectRaw('s.user_id, s.record_at, s.server_rate, NULL as server_id, NULL as server_name,
                NULL as raw_u, NULL as raw_d,
                CASE WHEN s.u > COALESCE(a.u,0) THEN s.u - COALESCE(a.u,0) ELSE 0 END as u,
                CASE WHEN s.d > COALESCE(a.d,0) THEN s.d - COALESCE(a.d,0) ELSE 0 END as d');
        $details->leftJoin('v2_server as n', 'n.id', '=', 't.server_id')
            ->select(['t.user_id', 't.record_at', 't.server_rate', 't.server_id', 'n.name as server_name',
                't.raw_u', 't.raw_d', 't.u', 't.d']);

        return DB::query()->fromSub($details->unionAll($legacy), 'usage_rows')
            ->orderByDesc('record_at')->orderBy('server_id')->orderBy('server_rate');
    }

    public static function format(object $row): array
    {
        $day = TrafficCalendar::now($row->record_at);
        return [
            'user_id' => (int) $row->user_id, 'server_id' => $row->server_id,
            'server_name' => $row->server_name ?? ($row->server_id ? "节点 #{$row->server_id}" : '历史汇总（未记录节点）'),
            'record_at' => (int) $row->record_at, 'record_date' => $day->toDateString(),
            'server_rate' => $row->server_rate, 'raw_u' => $row->raw_u, 'raw_d' => $row->raw_d,
            'u' => (int) $row->u, 'd' => (int) $row->d,
        ];
    }
}

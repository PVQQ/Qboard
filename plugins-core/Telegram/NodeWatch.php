<?php

namespace Plugin\Telegram;

use App\Models\Server;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Notices when nodes stop reporting to the panel, and when they come back. */
final class NodeWatch
{
    private const STATE = 'telegram_node_watch';
    private const LISTED = 20;

    /**
     * Reports each outage and each recovery once.
     *
     * @param callable(string): void $send
     */
    public function check(int $minutes, callable $send): void
    {
        $now = now()->timestamp;
        $state = Cache::get(self::STATE) ?? [];
        // While the panel itself was down no node could report. Give them all time to do so again.
        $resumed = $now - ($state['ran_at'] ?? 0) > 180;
        $watchingSince = $resumed ? $now : $state['since'];

        $seen = $down = $lost = $recovered = [];
        // A child node reports through its parent.
        $nodes = Server::where(fn ($query) => $query->whereNull('parent_id')->orWhere('parent_id', 0))
            ->orderBy('sort')->get();
        foreach ($nodes as $node) {
            $lastSeen = $node->last_check_at ?? $state['seen'][$node->id] ?? null;
            if (!$lastSeen) {
                continue; // It has never connected.
            }
            $seen[$node->id] = $lastSeen;
            $downSince = $state['down'][$node->id] ?? null;

            // Only a new report ends an outage. Raising the limit does not.
            if ($downSince && $lastSeen > $downSince && $now - $lastSeen < $minutes * 60) {
                $recovered[] = sprintf('%s，离线约 %d 分钟', $this->label($node), max(1, intdiv($now - $downSince, 60)));
            } elseif ($downSince) {
                $down[$node->id] = $downSince;
            } elseif ($now - max($lastSeen, $watchingSince) >= $minutes * 60) {
                $down[$node->id] = $lastSeen;
                $lost[] = $this->label($node) . '，最后上报 '
                    . Carbon::createFromTimestamp($lastSeen, config('app.timezone'))->format('m-d H:i');
            }
        }

        if ($lost && count($seen) > 1 && count($down) === count($seen)) {
            array_unshift($lost, '所有节点都已离线，也可能是节点无法访问面板。');
        }

        // Only what has been reported counts. After a failure, the next check finds the rest again.
        $reported = $state['down'] ?? [];
        try {
            if ($lost) {
                $send($this->message('🔴 *节点离线*', $lost));
            }
            $reported = $down + $reported;
            if ($recovered) {
                $send($this->message('🟢 *节点已恢复*', $recovered));
            }
            $reported = $down;
        } finally {
            Cache::forever(self::STATE, ['ran_at' => $now, 'since' => $watchingSince, 'seen' => $seen, 'down' => $reported]);
        }
    }

    private function label(Server $node): string
    {
        // Telegram refuses messages of more than 4096 characters.
        return Markdown::escape(Str::limit($node->name, 40)) . ' (' . Markdown::escape(Str::limit((string) $node->host, 60)) . ')';
    }

    private function message(string $title, array $lines): string
    {
        $more = count($lines) - self::LISTED;

        return "$title\n" . implode("\n", array_slice($lines, 0, self::LISTED))
            . ($more > 0 ? "\n另有 $more 个节点" : '');
    }
}

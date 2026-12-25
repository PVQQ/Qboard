<?php

namespace Plugin\Telegram;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Recognises administrator sign-ins from a network that was not used before. */
final class AdminSignIns
{
    private const REMEMBERED = 50;

    /** @return string|null The message to send, or null if this sign-in is nothing new. */
    public function check(User $user, ?string $ip, string $device, string $region): ?string
    {
        if (!$user->is_admin || !$ip) {
            return null;
        }

        if (in_array($this->network($ip), $this->known($user), true)) {
            return null;
        }

        return implode("\n", [
            '🔐 *管理员从新的网络登录*',
            '账号：' . Markdown::escape($user->email),
            '时间：' . Carbon::now(config('app.timezone'))->format('Y-m-d H:i:s'),
            "IP：$ip" . ($region !== '' ? " ($region)" : ''),
            '设备：' . Markdown::escape(mb_substr(mb_scrub($device), 0, 150) ?: '未知'),
            '如果不是你本人，请立即修改密码。',
        ]);
    }

    /** Call this after the message is on its way. Otherwise a failure would silence the network for good. */
    public function remember(User $user, string $ip): void
    {
        Cache::forever($this->key($user), array_slice([...$this->known($user), $this->network($ip)], -self::REMEMBERED));
    }

    private function known(User $user): array
    {
        return Cache::get($this->key($user)) ?? [];
    }

    private function key(User $user): string
    {
        return "telegram_admin_networks:{$user->id}";
    }

    // Home and mobile connections change address often, so compare IPv4 /24 and IPv6 /48 networks.
    private function network(string $ip): string
    {
        $binary = inet_pton($ip) ?: $ip;
        // A web server that listens on IPv6 can report IPv4 visitors as "::ffff:203.0.113.5".
        if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) {
            $binary = substr($binary, 12);
        }

        return bin2hex(substr($binary, 0, strlen($binary) === 4 ? 3 : 6));
    }
}

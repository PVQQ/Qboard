<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

final class TrafficTheme
{
    // Only the bundled Xboard theme ships this compiled Vue entry.
    public static function publish(string $directory): void
    {
        $source = File::get(base_path('theme/Xboard/assets/umi.js'));
        $patches = [
            'key:"record_at",render:e=>qf(e.record_at)},{title:t("实际上行")' =>
                'key:"record_at",render:e=>e.record_date},{title:t("节点名称"),key:"server_name"},{title:t("实际上行")',
            'Qf(e.u/parseFloat(e.server_rate))' => 'boardTransfer(e,"u",Qf)',
            'Qf(e.d/parseFloat(e.server_rate))' => 'boardTransfer(e,"d",Qf)',
            'columns:n,data:o.value,"scroll-x":600' => 'columns:n,data:o.value,"scroll-x":800',
        ];
        $icons = '';
        try {
            $patches += ThemePages::patches($source);
            $icons = ThemePages::icons();
        } catch (\Throwable $e) {
            // Members still get the theme with its own plan and guide pages.
            Log::warning('The new plan and guide pages are not in use: ' . $e->getMessage());
        }
        foreach ($patches as $from => $to) {
            if (substr_count($source, $from) !== 1) {
                Log::warning('Review the traffic log in the bundled Xboard theme');
                File::replace($directory . '/assets/umi-traffic.js', $source, 0644);
                return;
            }
        }
        $helper = <<<'JS'
function boardTransfer(row, direction, format) {
    const raw = row['raw_'+direction];
    const rate = Number(row.server_rate);
    return raw != null ? format(raw) : rate > 0 ? format(row[direction]/rate) : '—';
}
JS;
        File::replace($directory . '/assets/umi-traffic.js', $icons . strtr($source, $patches) . "\n" . $helper, 0644);
    }
}

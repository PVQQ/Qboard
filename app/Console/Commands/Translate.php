<?php

namespace App\Console\Commands;

use App\Services\Translation\TranslationService;
use Illuminate\Console\Command;

class Translate extends Command
{
    protected $signature = 'xboard:translate';
    protected $description = 'Translate articles and pages that are new or have changed';

    public function handle(TranslationService $translations): int
    {
        if (config('queue.default') === 'sync') {
            while ($translations->run(60));
        } elseif ($translations->pending()) {
            $translations->start();
        }

        return self::SUCCESS;
    }
}

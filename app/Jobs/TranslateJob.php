<?php

namespace App\Jobs;

use App\Services\Translation\TranslationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Translates what is missing. One job at a time, so that a long article does not keep other jobs waiting. */
class TranslateJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // The queue takes a job for lost after 90 seconds. The last request can start at second 15 and take 50, and a test 12 more.
    private const WORK = 15;
    public int $timeout = 80;
    public int $uniqueFor = 600;
    // After an error that nobody expected, asking again would only cost money.
    public int $maxExceptions = 1;

    public function __construct()
    {
        // Its workers do not handle orders or sign-in emails.
        $this->onQueue('send_email_mass');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping())->releaseAfter(20)->expireAfter(85)];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function handle(TranslationService $translations): void
    {
        if ($translations->run(self::WORK)) {
            self::dispatch()->delay(1);
        }
    }
}

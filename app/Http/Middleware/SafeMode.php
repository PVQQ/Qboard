<?php

namespace App\Http\Middleware;

use Closure;

class SafeMode
{
    /** In safe mode, the site only answers at its own address. */
    public function handle($request, Closure $next)
    {
        if (admin_setting('app_url') && admin_setting('safe_mode_enable', 0)) {
            abort_if($request->getHost() !== parse_url(admin_setting('app_url'), PHP_URL_HOST), 403);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Services\Backup;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pharmacy's computer has no scheduler, so the app takes its own daily copy the first time
 * somebody opens it each day. It never gets in the way: a backup that fails is ignored here and
 * reported in the settings screen (and by php artisan pharmacy:backups).
 */
class EnsureDailyBackup
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            app(Backup::class)->autoDaily();
        } catch (\Throwable $e) {
            // the app must open even when the disk is full or the folder is read-only
        }

        return $next($request);
    }
}

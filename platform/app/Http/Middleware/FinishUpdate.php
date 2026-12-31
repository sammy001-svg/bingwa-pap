<?php

namespace App\Http\Middleware;

use App\Services\Updater;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/** The first visit after an update finishes it, before any page meets a database that is still the old one. */
class FinishUpdate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Updater::waiting()) {
            try {
                $done = app(Updater::class)->run();
            } catch (Throwable $e) {
                report($e);
                $done = false;
            }
            if (! $done) {
                throw new ServiceUnavailableHttpException(60, 'The site is being updated. Try again in a minute.');
            }
        }

        return $next($request);
    }
}

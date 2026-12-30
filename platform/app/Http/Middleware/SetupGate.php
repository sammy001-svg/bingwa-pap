<?php

namespace App\Http\Middleware;

use App\Support\Setup;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/** Sends every visitor to the installer until the site is ready, and closes the installer for good afterwards. */
class SetupGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $here = $request->is('setup', 'setup/*');
        if (! Setup::pending()) {
            return $here ? redirect()->route('login') : $next($request);
        }
        if ($request->headers->get('X-Forwarded-Proto') === 'https') {
            URL::forceScheme('https');
        }
        if ($here) {
            return $next($request);
        }

        return $request->is('api/*') ? response()->json(['message' => 'This site is not set up yet.'], 503) : redirect()->route('setup');
    }
}

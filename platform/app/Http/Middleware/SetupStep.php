<?php

namespace App\Http\Middleware;

use App\Http\Controllers\SetupController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Uses the answers so far, and sends anyone who jumps ahead back to the step they are at. */
class SetupStep
{
    public function handle(Request $request, Closure $next, string ...$needs): Response
    {
        $saved = $request->session()->get('setup', []);
        foreach ($needs as $answer) {
            if (empty($saved[$answer])) {
                return redirect()->route('setup')->withErrors(['setup' => 'Your answers were kept for two hours and are gone now. Please fill them in again.']);
            }
        }
        if (isset($saved['database'])) {
            SetupController::useDatabase($saved['database']);
        }

        return $next($request);
    }
}

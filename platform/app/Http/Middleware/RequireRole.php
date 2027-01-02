<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        // An account without a shop is asked to open one, instead of being told that it may not come in.
        if ($request->user()?->role === Role::Customer && in_array(Role::Agent->value, $roles, true) && $request->isMethod('GET')) {
            return redirect()->route('account');
        }
        abort_unless(in_array($request->user()?->role->value, $roles, true), 403);

        return $next($request);
    }
}

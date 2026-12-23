<?php

namespace HasinHayder\TyroDashboard\Http\Middleware;

use Closure;
use HasinHayder\TyroDashboard\Support\MediaAccess;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCanAccessMedia {
    public function handle(Request $request, Closure $next): Response {
        abort_unless(MediaAccess::allows($request->user()), 403);

        return $next($request);
    }
}

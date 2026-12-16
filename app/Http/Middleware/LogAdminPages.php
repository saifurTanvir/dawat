<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Activity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** F201: which admin pages each person opens (full page loads only, once per 10 minutes). */
class LogAdminPages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();
        if ($request->isMethod('GET') && ! $request->header('X-Livewire') && $user instanceof User
            && $response->getStatusCode() < 400 && Activity::watched($user)) {
            Activity::page($user, $request->path());
        }

        return $response;
    }
}

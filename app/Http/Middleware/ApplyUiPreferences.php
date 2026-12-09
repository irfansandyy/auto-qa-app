<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class ApplyUiPreferences
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->user()?->locale ?? $request->cookie('autoqa_locale', 'en');
        $theme = $request->user()?->theme ?? $request->cookie('autoqa_theme', 'dark');
        $accent = $request->user()?->accent ?? $request->cookie('autoqa_accent', User::DEFAULT_ACCENT);

        app()->setLocale(in_array($locale, ['en', 'id'], true) ? $locale : 'en');
        View::share('theme', in_array($theme, ['light', 'dark'], true) ? $theme : 'dark');
        View::share('accent', in_array($accent, User::ACCENTS, true) ? $accent : User::DEFAULT_ACCENT);

        $response = $next($request);
        if ($request->user() !== null && ! $response->headers->hasCacheControlDirective('no-store')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every web page needs a signed-in user, unless config('access.public') lists it.
 *
 * Controllers still ask for "auth" themselves, but one that forgets is no longer open to
 * strangers: a new page is private until someone makes it public on purpose.
 * tests/Feature/LoginRequiredTest.php checks every route. See docs/access-control.md.
 */
class RequireLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() || $request->is(...(array) config('access.public', []))) {
            return $next($request);
        }

        // Pages go to the sign-in page (and back afterwards); JSON requests get a 401.
        throw new AuthenticationException('Unauthenticated.', [], $request->expectsJson() ? null : route('login'));
    }
}

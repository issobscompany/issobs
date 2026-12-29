<?php

namespace App\Support;

use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A month or date typed wrongly in a form or address, e.g. "20278-01" (a five-figure year).
 * Pages read dates in many places; one that cannot be read used to be a server error. Now the
 * user goes back to the form with a message (bootstrap/app.php).
 *
 * Only when the unreadable text came from the request itself: a bad date in our own data or
 * code is still a real error, and is still logged.
 */
final class BadDateInput
{
    /** The text the user sent that could not be read as a date, or null when it is not their input. */
    public static function find(Throwable $e, Request $request): ?string
    {
        while (! $e instanceof InvalidFormatException) {
            if (! $e = $e->getPrevious()) {
                return null;   // some other error
            }
        }

        $sent = [$request->query->all(), $request->request->all(), $request->isJson() ? $request->json()->all() : [],
            $request->route()?->originalParameters() ?? []];
        $found = null;
        array_walk_recursive($sent, function ($value) use ($e, &$found) {
            $value = is_string($value) ? trim($value) : '';
            if ($found === null && $value !== '' && (
                preg_match('/^\d{5,}-\d{1,2}(-\d{1,2})?$/', $value)
                || str_contains($e->getMessage(), "'" . $value))) {
                $found = $value;
            }
        });

        return $found;
    }

    public static function response(string $value, Request $request): Response
    {
        $message = 'The date "' . mb_substr($value, 0, 30) . '" could not be read. Choose it again: the year has four digits, e.g. ' . now()->format('Y') . '.';

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => $message], 422);
        }

        // Back to the form; never to this same address, which would only fail again.
        $back = url()->previous(route('home'));
        if ($back === $request->fullUrl()) {
            $back = route('home');
        }

        return redirect()->to($back)->withInput($request->except(['password', 'password_confirmation', '_token']))->with('bad_date', $message);
    }
}

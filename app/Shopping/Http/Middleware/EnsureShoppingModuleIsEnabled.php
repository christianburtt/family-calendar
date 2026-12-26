<?php

namespace App\Shopping\Http\Middleware;

use App\Models\Calendar;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the shopping routes behind the household's module switch.
 *
 * The household is whatever calendar the viewer is currently looking at, so a
 * member of two households only reaches the shopping list of the one on screen.
 * The resolved calendar is put on the request so controllers do not look it up
 * again and cannot drift from the one that was checked.
 */
class EnsureShoppingModuleIsEnabled
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $calendar = $request->user()?->currentCalendar();

        abort_if($calendar === null, 403, __('Join a calendar before opening shopping.'));

        abort_unless(
            $calendar->hasModule(Calendar::MODULE_SHOPPING),
            403,
            __('Shopping is not enabled for this household.'),
        );

        $request->attributes->set('shopping_calendar', $calendar);

        return $next($request);
    }
}

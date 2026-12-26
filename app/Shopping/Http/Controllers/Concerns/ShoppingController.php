<?php

namespace App\Shopping\Http\Controllers\Concerns;

use App\Http\Controllers\Controller;
use App\Models\Calendar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Shared plumbing for the shopping controllers.
 */
abstract class ShoppingController extends Controller
{
    /**
     * The calendar the middleware checked, or a 403 when it is missing.
     *
     * The shopping routes sit behind EnsureShoppingModuleIsEnabled, which
     * resolves the household once. Reading it back here keeps every controller
     * on the same calendar that was authorised.
     */
    protected function calendar(Request $request): Calendar
    {
        $calendar = $request->attributes->get('shopping_calendar');

        abort_unless($calendar instanceof Calendar, 403, __('Shopping is not enabled for this household.'));

        return $calendar;
    }

    /**
     * Ensure a calendar-scoped model belongs to the active shopping calendar.
     */
    protected function ensureInCalendar(Request $request, Model $model): void
    {
        abort_unless(
            (int) $model->getAttribute('calendar_id') === $this->calendar($request)->id,
            404,
        );
    }
}

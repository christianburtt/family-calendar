<?php

namespace App\Shopping\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Calendar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Switches a household's shopping module on or off.
 */
class ShoppingModuleController extends Controller
{
    /**
     * Turn the module on or off for a calendar.
     */
    public function update(Request $request, Calendar $calendar): RedirectResponse
    {
        Gate::authorize('manage', $calendar);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $calendar->setModule(Calendar::MODULE_SHOPPING, (bool) $validated['enabled']);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $validated['enabled']
                ? __('Shopping is now available to everyone on :name.', ['name' => $calendar->name])
                : __('Shopping is hidden from everyone on :name.', ['name' => $calendar->name]),
        ]);

        return back();
    }
}

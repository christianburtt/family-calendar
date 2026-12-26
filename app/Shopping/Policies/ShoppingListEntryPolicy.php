<?php

namespace App\Shopping\Policies;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Models\ShoppingListEntry;

/**
 * Who may view, edit, and delete a household's shopping list entries.
 */
class ShoppingListEntryPolicy
{
    /**
     * Determine whether the user can view the list entry.
     */
    public function view(User $user, ShoppingListEntry $entry): bool
    {
        return $this->calendarAllows($user, $entry->calendar);
    }

    /**
     * Determine whether the user can update or toggle the list entry.
     */
    public function update(User $user, ShoppingListEntry $entry): bool
    {
        return $this->calendarAllows($user, $entry->calendar);
    }

    /**
     * Determine whether the user can delete the list entry.
     */
    public function delete(User $user, ShoppingListEntry $entry): bool
    {
        return $this->calendarAllows($user, $entry->calendar);
    }

    /**
     * Whether the user is an approved member of a household with shopping on.
     */
    private function calendarAllows(User $user, ?Calendar $calendar): bool
    {
        return $calendar !== null
            && $calendar->hasModule(Calendar::MODULE_SHOPPING)
            && $calendar->hasActiveMember($user);
    }
}

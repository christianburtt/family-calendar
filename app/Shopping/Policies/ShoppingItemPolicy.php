<?php

namespace App\Shopping\Policies;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Models\ShoppingItem;

/**
 * Who may view, edit, and delete a household's catalog items.
 */
class ShoppingItemPolicy
{
    /**
     * Determine whether the user can view the catalog item.
     */
    public function view(User $user, ShoppingItem $item): bool
    {
        return $this->calendarAllows($user, $item->calendar);
    }

    /**
     * Determine whether the user can update the catalog item.
     */
    public function update(User $user, ShoppingItem $item): bool
    {
        return $this->calendarAllows($user, $item->calendar);
    }

    /**
     * Determine whether the user can delete the catalog item.
     */
    public function delete(User $user, ShoppingItem $item): bool
    {
        return $this->calendarAllows($user, $item->calendar);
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

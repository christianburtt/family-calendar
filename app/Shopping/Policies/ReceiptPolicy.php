<?php

namespace App\Shopping\Policies;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Models\Receipt;

/**
 * Who may view, edit, confirm, retry, and delete a household's receipts.
 */
class ReceiptPolicy
{
    /**
     * Determine whether the user can view the receipt and its files.
     */
    public function view(User $user, Receipt $receipt): bool
    {
        return $this->calendarAllows($user, $receipt->calendar);
    }

    /**
     * Determine whether the user can edit, confirm, or retry the receipt.
     */
    public function update(User $user, Receipt $receipt): bool
    {
        return $this->calendarAllows($user, $receipt->calendar);
    }

    /**
     * Determine whether the user can delete the receipt and its files.
     */
    public function delete(User $user, Receipt $receipt): bool
    {
        return $this->calendarAllows($user, $receipt->calendar);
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

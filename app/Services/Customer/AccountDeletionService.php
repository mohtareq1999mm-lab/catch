<?php

namespace App\Services\Customer;

use App\Enums\UserType;
use App\Models\UserDeviceToken;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Marvel\Database\Models\User;

class AccountDeletionService
{
    /**
     * Soft-delete a customer's own account while preserving their orders.
     *
     * @throws AuthorizationException
     */
    public function deleteCustomerAccount(User $user): void
    {
        if ($user->type !== UserType::USER->value || $user->hasRole('super_admin')) {
            throw new AuthorizationException(__('message.ERROR.ADMIN_ACCOUNT_CANNOT_BE_SELF_DELETED'));
        }

        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();

            UserDeviceToken::query()
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            $user->delete();
        });
    }
}

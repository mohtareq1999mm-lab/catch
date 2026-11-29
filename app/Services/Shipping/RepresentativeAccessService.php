<?php

declare(strict_types=1);

namespace App\Services\Shipping;

use App\Models\Shipping\DeliveryRepresentative;
use Illuminate\Contracts\Auth\Authenticatable;

class RepresentativeAccessService
{
    public function findActiveRepresentative(Authenticatable $user): ?DeliveryRepresentative
    {
        return DeliveryRepresentative::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('is_active', true)
            ->first();
    }
}

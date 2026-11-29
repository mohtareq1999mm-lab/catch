<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Shipping\DeliveryRepresentative;
use App\Services\Shipping\RepresentativeAccessService;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

class DeliveryRepresentativePolicy
{
    public function __construct(private readonly RepresentativeAccessService $access)
    {
    }

    public function access(Authenticatable $user, ?DeliveryRepresentative $representative = null): Response
    {
        // Middleware passes the already-resolved model; direct Gate checks can
        // omit it and let the shared lookup resolve the active profile.
        $representative ??= $this->access->findActiveRepresentative($user);

        $allowed = $representative instanceof DeliveryRepresentative
            && (int) $representative->user_id === (int) $user->getAuthIdentifier()
            && (bool) $representative->is_active;

        return $allowed
            ? Response::allow()
            : Response::deny(__('shipping.representative_profile_required'));
    }
}

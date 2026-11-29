<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Shipping\DeliveryRepresentative;
use App\Services\Shipping\RepresentativeAccessService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class EnsureDeliveryRepresentative
{
    public function __construct(private readonly RepresentativeAccessService $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) {
            abort(401);
        }

        $representative = $this->access->findActiveRepresentative($user);
        $result = Gate::forUser($user)->inspect('access', [DeliveryRepresentative::class, $representative]);
        if ($result->denied()) {
            // The global handler maps AuthorizationException to a generic
            // message. Translate the policy denial through abort() instead so
            // clients keep the existing localized 403 contract.
            abort(403, $result->message() ?: __('shipping.representative_profile_required'));
        }

        $request->attributes->set('deliveryRepresentative', $representative);

        return $next($request);
    }
}

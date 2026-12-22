<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Services\Customer\AccountDeletionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Marvel\Traits\ApiResponse;

class AccountController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly AccountDeletionService $accountDeletionService)
    {
        $this->middleware('auth:sanctum');
    }

    /**
     * Allow an authenticated customer to delete their own account while keeping orders intact.
     */
    public function destroy(Request $request): JsonResponse
    {
        try {
            $this->accountDeletionService->deleteCustomerAccount($request->user());

            return $this->apiResponse(__('message.MESSAGE.ACCOUNT_DELETED_SUCCESSFULLY'), 200, true);
        } catch (AuthorizationException $e) {
            return $this->apiResponse($e->getMessage(), 403, false);
        }
    }
}

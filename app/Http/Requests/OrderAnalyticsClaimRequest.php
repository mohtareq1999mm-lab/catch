<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates GA4 purchase claim / acknowledgment requests.
 *
 * Ownership and paid-state rules are enforced by the controller and the
 * payload service; this request only shapes the optional claim input.
 */
class OrderAnalyticsClaimRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'acknowledge' => ['sometimes', 'boolean'],
            'claim_token' => ['sometimes', 'nullable', 'string', 'max:128'],
        ];
    }
}

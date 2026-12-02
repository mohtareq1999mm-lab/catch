<?php

namespace Marvel\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Marvel\Enums\FulfillmentType;

class OrderCreateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    protected function prepareForValidation(): void
    {
        // The flow service normalizes case/whitespace; normalize early so
        // 'LOCAL' / ' local ' pass the allow-list like the service accepts.
        if ($this->has('shipping_type') && is_string($this->input('shipping_type'))) {
            $normalized = strtolower(trim($this->input('shipping_type')));
            $this->merge(['shipping_type' => $normalized === '' ? null : $normalized]);
        }
    }
    public function rules()
    {
        $fulfillmentValues = [FulfillmentType::DELIVERY, FulfillmentType::PICKUP];

        // D4 — a cart with no physical lines does not require delivery data.
        $requiresShipping = $this->cartHasPhysicalItems();

        return [
            'name' => ['required', 'string', 'max:255'],
            'user_phone' => ['required', 'string', 'max:255'],
            'user_email' => ['nullable', 'sometimes', 'email', 'max:255'],
            'address' => [
                Rule::requiredIf(fn () => $requiresShipping && $this->input('fulfillment_type') !== FulfillmentType::PICKUP),
                'nullable',
                'array',
            ],
            'notes' => ['nullable', 'string'],
            'selected_promotion_id' => ['nullable', 'integer', 'exists:promotions,id'],
            'selected_gift_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'type' => ['nullable', 'in:mobile,web'],
            'fulfillment_type' => [
                'nullable',
                'string',
                Rule::in($this->input('payment_method') === 'pay_at_cashier'
                    ? [FulfillmentType::PICKUP]
                    : $fulfillmentValues
                ),
            ],
            'payment_method' => ['nullable', 'string', 'in:online,cod,pay_at_cashier'],
            'gateway' => ['nullable', 'string', 'max:50'],
            // Order Status Flow selector. Optional: omitted/empty defaults to
            // local in the service layer so existing clients keep working.
            // Controlled values only (local|international); availability
            // (active flow) is validated fail-closed at creation.
            // Multi-flow: an explicit flow_code (stable identity, preferred)
            // or flow_id selects ONE flow among the type's flows; when both a
            // type and a flow are supplied they must match (flow_mismatch).
            'shipping_type' => [
                'nullable',
                'string',
                Rule::in(\App\Services\OrderFlow\OrderFlowService::SUPPORTED_SHIPPING_TYPES),
            ],
            'flow_code' => [
                'nullable',
                'string',
                'max:50',
                'exists:order_flows,code',
            ],
            'flow_id' => [
                'nullable',
                'integer',
                'exists:order_flows,id',
            ],
            // Dynamic Flow Inputs (validated against the resolved flow's
            // checkout-required definitions inside OrderService; unknown
            // keys and missing required inputs fail closed with 422).
            'flow_values' => ['nullable', 'array'],
            'governorate_id' => [
                Rule::requiredIf(fn () => $requiresShipping && $this->input('fulfillment_type') === FulfillmentType::DELIVERY),
                'integer',
                'exists:governorates,id',
            ],
            'pickup_location_id' => [
                'nullable',
                'integer',
                Rule::requiredIf(fn () => $this->input('fulfillment_type') === FulfillmentType::PICKUP),
                'exists:pickup_locations,id',
            ],
            'analytics' => ['nullable', 'array'],
            'analytics.client_id' => ['nullable', 'string', 'max:64'],
            'analytics.session_id' => ['nullable', 'string', 'max:32'],
            'analytics.consent' => ['nullable', 'array'],
            'analytics.consent.ad_user_data' => ['nullable', 'string', 'in:GRANTED,DENIED,granted,denied'],
            'analytics.consent.ad_personalization' => ['nullable', 'string', 'in:GRANTED,DENIED,granted,denied'],
        ];
    }

    /**
     * D4 — true when the active cart contains at least one PHYSICAL line
     * (including gifts). Digital-only carts ship nothing.
     */
    private function cartHasPhysicalItems(): bool
    {
        $user = $this->user();

        if (!$user) {
            return true;
        }

        return \Marvel\Database\Models\CartItem::query()
            ->whereHas('cart', fn ($q) => $q->where('user_id', $user->id)->where('status', 'active'))
            ->whereHas('product', fn ($q) => $q->where(function ($inner) {
                $inner->whereNull('item_type')->orWhere('item_type', '!=', \Marvel\Enums\ItemType::DIGITAL);
            }))
            ->exists();
    }


    public function messages(): array
    {
        $messages = [];
        if ($this->input('payment_method') === 'pay_at_cashier') {
            $messages['fulfillment_type.in'] = __('checkout.pay_at_cashier_requires_pickup');
        }
        return $messages;
    }

    public function failedValidation(Validator $validator)
    {
        throw new ValidationException($validator);
    }
}
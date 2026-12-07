<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\GoogleAdCampaignType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGoogleAdCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $campaignType = strtoupper((string) $this->input('campaign_type', GoogleAdCampaignType::SEARCH->value));

        $headlineRules = match ($campaignType) {
            GoogleAdCampaignType::SHOPPING->value => ['nullable', 'array', 'max:15'],
            GoogleAdCampaignType::DISPLAY->value => ['required', 'array', 'min:1', 'max:5'],
            default => ['required', 'array', 'min:3', 'max:15'],
        };

        $descriptionRules = match ($campaignType) {
            GoogleAdCampaignType::SHOPPING->value => ['nullable', 'array', 'max:5'],
            GoogleAdCampaignType::DISPLAY->value => ['required', 'array', 'min:1', 'max:5'],
            default => ['required', 'array', 'min:2', 'max:4'],
        };

        return [
            'campaign_type' => ['nullable', 'string', Rule::in(GoogleAdCampaignType::values())],
            'daily_budget' => ['required', 'numeric', 'min:1'],
            'cpc_bid' => ['nullable', 'numeric', 'min:0.01'],
            'headlines' => $headlineRules,
            'headlines.*' => ['required', 'string', 'max:30'],
            'descriptions' => $descriptionRules,
            'descriptions.*' => ['required', 'string', 'max:90'],
            'product_url' => ['nullable', 'url', 'max:2048'],

            // SEARCH specific
            'keywords' => ['nullable', 'array', 'max:20'],
            'keywords.*' => ['required', 'string', 'max:80'],

            // DISPLAY specific
            'long_headline' => [
                Rule::requiredIf($campaignType === GoogleAdCampaignType::DISPLAY->value),
                'nullable',
                'string',
                'max:90',
            ],
            'business_name' => [
                Rule::requiredIf($campaignType === GoogleAdCampaignType::DISPLAY->value),
                'nullable',
                'string',
                'max:25',
            ],

            // SHOPPING specific
            'merchant_id' => [
                Rule::requiredIf($campaignType === GoogleAdCampaignType::SHOPPING->value),
                'nullable',
                'string',
                'max:32',
            ],
            'sales_country' => ['nullable', 'string', 'size:2'],
            'campaign_priority' => ['nullable', 'integer', Rule::in([0, 1, 2])],
        ];
    }

    public function resolvedCampaignType(): GoogleAdCampaignType
    {
        $raw = strtoupper((string) ($this->validated('campaign_type') ?? GoogleAdCampaignType::SEARCH->value));

        return GoogleAdCampaignType::from($raw);
    }
}

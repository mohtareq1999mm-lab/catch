<?php

declare(strict_types=1);

namespace App\Enums;

use Google\Ads\GoogleAds\V25\Enums\AdGroupTypeEnum\AdGroupType;
use Google\Ads\GoogleAds\V25\Enums\AdvertisingChannelTypeEnum\AdvertisingChannelType;

enum GoogleAdCampaignType: string
{
    case SEARCH = 'SEARCH';
    case DISPLAY = 'DISPLAY';
    case SHOPPING = 'SHOPPING';
    case PERFORMANCE_MAX = 'PERFORMANCE_MAX';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::SEARCH => 'Search Campaign',
            self::DISPLAY => 'Display Campaign',
            self::SHOPPING => 'Shopping Campaign',
            self::PERFORMANCE_MAX => 'Performance Max Campaign',
        };
    }

    public function channelType(): int
    {
        return match ($this) {
            self::SEARCH => AdvertisingChannelType::SEARCH,
            self::DISPLAY => AdvertisingChannelType::DISPLAY,
            self::SHOPPING => AdvertisingChannelType::SHOPPING,
            self::PERFORMANCE_MAX => AdvertisingChannelType::PERFORMANCE_MAX,
        };
    }

    public function adGroupType(): ?int
    {
        return match ($this) {
            self::SEARCH => AdGroupType::SEARCH_STANDARD,
            self::DISPLAY => AdGroupType::DISPLAY_STANDARD,
            self::SHOPPING => AdGroupType::SHOPPING_PRODUCT_ADS,
            self::PERFORMANCE_MAX => null,
        };
    }

    public function requiresAdText(): bool
    {
        return match ($this) {
            self::SEARCH, self::DISPLAY, self::PERFORMANCE_MAX => true,
            self::SHOPPING => false,
        };
    }

    /**
     * Metadata for frontend dynamic form rendering.
     *
     * @return array<string, mixed>
     */
    public static function frontendOptions(): array
    {
        return array_map(
            static fn (self $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
                'requires_ad_text' => $type->requiresAdText(),
            ],
            self::cases()
        );
    }
}

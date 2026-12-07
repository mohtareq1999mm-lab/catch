<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Marvel\Database\Models\Product;

/**
 * Tracks Google Ads Search campaigns created and managed for a specific Product.
 *
 * @property int $id
 * @property int $product_id
 * @property string $campaign_type
 * @property ?string $google_budget_resource
 * @property ?string $google_campaign_id
 * @property ?string $google_campaign_resource
 * @property ?string $google_ad_group_resource
 * @property ?string $google_ad_resource
 * @property float $daily_budget
 * @property ?string $product_url
 * @property ?array $headlines
 * @property ?array $descriptions
 * @property ?array $campaign_settings
 * @property string $status
 * @property ?string $error_message
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property-read Product $product
 */
class GoogleAdCampaign extends Model
{
    public const STATUS_PROCESSING = 'PROCESSING';
    public const STATUS_PAUSED = 'PAUSED';
    public const STATUS_ENABLED = 'ENABLED';
    public const STATUS_FAILED = 'FAILED';

    protected $table = 'google_ad_campaigns';

    protected $fillable = [
        'product_id',
        'campaign_type',
        'google_budget_resource',
        'google_campaign_id',
        'google_campaign_resource',
        'google_ad_group_resource',
        'google_ad_resource',
        'daily_budget',
        'product_url',
        'headlines',
        'descriptions',
        'campaign_settings',
        'status',
        'error_message',
    ];

    protected $casts = [
        'daily_budget' => 'float',
        'headlines' => 'array',
        'descriptions' => 'array',
        'campaign_settings' => 'array',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('google_ad_campaigns')) {
            return;
        }

        Schema::table('google_ad_campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('google_ad_campaigns', 'campaign_type')) {
                $table->string('campaign_type', 32)
                    ->default('SEARCH')
                    ->after('product_id')
                    ->index('idx_google_ad_campaigns_type');
            }

            if (! Schema::hasColumn('google_ad_campaigns', 'campaign_settings')) {
                $table->json('campaign_settings')
                    ->nullable()
                    ->after('descriptions');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('google_ad_campaigns')) {
            return;
        }

        Schema::table('google_ad_campaigns', function (Blueprint $table) {
            if (Schema::hasColumn('google_ad_campaigns', 'campaign_type')) {
                $table->dropIndex('idx_google_ad_campaigns_type');
                $table->dropColumn('campaign_type');
            }

            if (Schema::hasColumn('google_ad_campaigns', 'campaign_settings')) {
                $table->dropColumn('campaign_settings');
            }
        });
    }
};

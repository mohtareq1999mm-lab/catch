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
            Schema::create('google_ad_campaigns', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('product_id')->index('idx_google_ad_campaigns_product_id');
                $table->string('google_budget_resource')->nullable();
                $table->string('google_campaign_id')->nullable()->index('idx_google_ad_campaigns_campaign_id');
                $table->string('google_campaign_resource')->nullable();
                $table->string('google_ad_group_resource')->nullable();
                $table->string('google_ad_resource')->nullable();
                $table->decimal('daily_budget', 10, 2);
                $table->string('product_url', 2048)->nullable();
                $table->json('headlines')->nullable();
                $table->json('descriptions')->nullable();
                $table->enum('status', ['PROCESSING', 'PAUSED', 'ENABLED', 'FAILED'])->default('PROCESSING');
                $table->text('error_message')->nullable();
                $table->timestamps();

                $table->foreign('product_id')
                    ->references('id')
                    ->on('products')
                    ->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('google_ad_campaigns');
    }
};

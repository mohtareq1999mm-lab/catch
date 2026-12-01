<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #126/#170: dedupe_key excludes the fingerprint key version, so it is the
 * notification claim. The legacy unique index includes the versioned
 * recipient_id and cannot stop a concurrent v1/v2 writer from claiming the
 * same notification twice.
 */
return new class extends Migration
{
    private const INDEX = 'shipment_notifications_dedupe_key_unique';

    public function up(): void
    {
        if (!Schema::hasTable('shipment_notifications') || !Schema::hasColumn('shipment_notifications', 'dedupe_key')) {
            return;
        }

        if ($this->indexExists()) {
            return;
        }

        Schema::table('shipment_notifications', function (Blueprint $table) {
            $table->unique('dedupe_key', self::INDEX);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('shipment_notifications') || !$this->indexExists()) {
            return;
        }

        Schema::table('shipment_notifications', function (Blueprint $table) {
            $table->dropUnique(self::INDEX);
        });
    }

    private function indexExists(): bool
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return false;
        }

        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'shipment_notifications')
            ->where('index_name', self::INDEX)
            ->exists();
    }
};

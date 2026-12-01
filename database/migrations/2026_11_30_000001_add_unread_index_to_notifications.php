<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The unread badge (polled by every open page through /api/pulse/pulse-check) asks for one person's unread
 * notifications: notifiable_type, notifiable_id and read_at IS NULL. The morph index covers the first two only, so the
 * database read every notification the person ever had. Additive only, and guarded: the table may be shared with other
 * platforms on the same database, so the index is added once and never assumed.
 */
return new class extends Migration
{
    private const INDEX = 'notifications_notifiable_read_at_index';

    public function up(): void
    {
        if (! Schema::hasTable('notifications') || Schema::hasIndex('notifications', self::INDEX)) {
            return;
        }

        Schema::table('notifications', function (Blueprint $table) {
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('notifications') && Schema::hasIndex('notifications', self::INDEX)) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }
    }
};

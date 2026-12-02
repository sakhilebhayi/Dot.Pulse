<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-2 (D-01, D-06): deleting an account used to delete other people's records with it, because these keys cascaded: the
 * messages in another business's thread, the reviews of a page, a page someone created that others also own, a report a
 * person made, a community or an offer they created. They now keep the row and lose the link (set null). The words are
 * already removed by the eraser (PrivacyEraser), which the account deletion runs first; this only stops the database from
 * taking the row as well. Nothing is rewritten: the columns become nullable and the key behaviour changes.
 */
return new class extends Migration
{
    /** @var array<string, string> table => column */
    private array $keys = [
        'pulse_messages' => 'user_id',
        'pulse_reviews' => 'user_id',
        'pulse_entities' => 'created_by',
        'pulse_reports' => 'reporter_id',
        'communities' => 'created_by',
        'pulse_offers' => 'created_by',
    ];

    public function up(): void
    {
        foreach ($this->keys as $table => $column) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) use ($column) {
                $t->dropForeign([$column]);
            });

            Schema::table($table, function (Blueprint $t) use ($column) {
                $t->unsignedBigInteger($column)->nullable()->change();
            });

            Schema::table($table, function (Blueprint $t) use ($column) {
                $t->foreign($column)->references('id')->on('users')->nullOnDelete();
            });
        }

        // D-07: the code asks people to opt in to the digest; the database default said "on".
        if (Schema::hasTable('pulse_notification_prefs') && Schema::hasColumn('pulse_notification_prefs', 'digest')) {
            Schema::table('pulse_notification_prefs', fn (Blueprint $t) => $t->boolean('digest')->default(false)->change());
        }
    }

    public function down(): void
    {
        // Not put back: a cascade that deletes other people's records is the behaviour this migration removes.
    }
};

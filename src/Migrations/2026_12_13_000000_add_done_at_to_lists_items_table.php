<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When an item was checked off: the UTC wall-clock literal of the node where
 * the check was made, NULL while the item is not done. Nullable with no
 * default and no data step: items that predate it keep NULL (not done), so
 * nothing on a live table is rewritten.
 */
return new class extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('clarion_app_lists_items', 'done_at')) {
            return;
        }

        Schema::table('clarion_app_lists_items', function (Blueprint $table) {
            $table->dateTime('done_at')->nullable()->after('position');
        });
    }

    public function down()
    {
        if (! Schema::hasColumn('clarion_app_lists_items', 'done_at')) {
            return;
        }

        Schema::table('clarion_app_lists_items', function (Blueprint $table) {
            $table->dropColumn('done_at');
        });
    }
};

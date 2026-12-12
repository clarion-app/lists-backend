<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An item's place in its list. Nullable with no default and no data step:
 * items that predate it keep NULL and are ordered by their created_at, so
 * nothing on a live table is rewritten.
 */
return new class extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('clarion_app_lists_items', 'position')) {
            return;
        }

        Schema::table('clarion_app_lists_items', function (Blueprint $table) {
            $table->bigInteger('position')->nullable()->after('name');
        });
    }

    public function down()
    {
        if (! Schema::hasColumn('clarion_app_lists_items', 'position')) {
            return;
        }

        Schema::table('clarion_app_lists_items', function (Blueprint $table) {
            $table->dropColumn('position');
        });
    }
};

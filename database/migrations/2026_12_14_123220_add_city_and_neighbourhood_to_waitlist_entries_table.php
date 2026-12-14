<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waitlist_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('waitlist_entries', 'city')) {
                $table->string('city', 100)->nullable()->after('topic');
            }
            if (! Schema::hasColumn('waitlist_entries', 'neighbourhood')) {
                $table->string('neighbourhood', 100)->nullable()->after('city');
            }
        });
    }

    public function down(): void
    {
        Schema::table('waitlist_entries', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('waitlist_entries', 'city')) {
                $columns[] = 'city';
            }
            if (Schema::hasColumn('waitlist_entries', 'neighbourhood')) {
                $columns[] = 'neighbourhood';
            }
            if (! empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('series', function (Blueprint $table) {
            if (! Schema::hasColumn('series', 'genre')) {
                $table->string('genre', 32)->nullable()->after('description');
            }
            if (! Schema::hasColumn('series', 'poster_url')) {
                $table->string('poster_url', 2048)->nullable()->after('cover_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('series', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('series', 'genre')) {
                $columns[] = 'genre';
            }
            if (Schema::hasColumn('series', 'poster_url')) {
                $columns[] = 'poster_url';
            }
            if (! empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};

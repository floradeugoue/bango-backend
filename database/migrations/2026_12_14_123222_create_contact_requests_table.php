<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_requests', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32)->index(); // owner | agent | artist
            $table->string('name', 120);
            $table->string('contact', 255);
            $table->string('city', 100)->nullable();
            $table->string('neighbourhood', 100)->nullable();
            $table->unsignedInteger('units_count')->nullable();
            $table->json('links')->nullable();
            $table->text('message')->nullable();
            $table->string('locale', 10)->default('fr');
            $table->boolean('consent')->default(true);
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_requests');
    }
};

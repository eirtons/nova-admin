<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('url_rules')) {
            return;
        }

        Schema::create('url_rules', function (Blueprint $table) {
            $table->id();
            $table->string('source_path', 320)->unique();
            $table->unsignedSmallInteger('status_code'); // 301 | 410
            $table->string('target_path', 320)->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->index(['status_code', 'target_path']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('url_rules');
    }
};

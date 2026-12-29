<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company settings: who this install belongs to and how its documents are numbered
 * (App\Support\Company). Every install starts empty and is filled in on the settings
 * page; until then config/company.php gives the fallback. Settings already saved are
 * never touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('company_settings')) {
            Schema::create('company_settings', function (Blueprint $table) {
                $table->string('key', 60)->primary();
                $table->text('value')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_settings');
    }
};

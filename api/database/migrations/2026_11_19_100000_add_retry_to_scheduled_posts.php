<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_posts', function (Blueprint $table) {
            $table->unsignedTinyInteger('attempts')->default(0); // reintentos automáticos ya hechos
            $table->dateTime('retry_at')->nullable();            // próximo reintento tras un fallo temporal
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_posts', function (Blueprint $table) {
            $table->dropColumn(['attempts', 'retry_at']);
        });
    }
};

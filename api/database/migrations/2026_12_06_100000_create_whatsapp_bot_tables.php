<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_bots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('timezone', 64)->default('America/Santo_Domingo');
            $table->json('business_hours')->nullable(); // {"1":["09:00","18:00"],...}; null = siempre abierto
            $table->text('welcome_text')->nullable();
            $table->text('fallback_text')->nullable();
            $table->text('away_text')->nullable();
            $table->json('handoff_keywords')->nullable();
            $table->text('handoff_text')->nullable();
            $table->unsignedSmallInteger('handoff_minutes')->default(120);
            $table->timestamps();
        });

        Schema::create('whatsapp_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('enabled')->default(true);
            $table->json('keywords')->nullable();
            $table->text('reply_text');
            $table->json('buttons')->nullable(); // hasta 3 respuestas rápidas
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('whatsapp_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('wa_id', 32);
            $table->string('name', 120)->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('welcomed_at')->nullable();
            $table->timestamp('last_away_at')->nullable();
            $table->timestamp('paused_until')->nullable(); // un humano atiende: el bot calla hasta esta hora
            $table->timestamps();
            $table->unique(['user_id', 'wa_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_contacts');
        Schema::dropIfExists('whatsapp_rules');
        Schema::dropIfExists('whatsapp_bots');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Bandeja de WhatsApp (historial de cada chat), imagen/PDF en reglas y estado extra del contacto.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_contact_id')->constrained()->cascadeOnDelete();
            $table->string('author', 10); // customer | bot | human
            $table->text('body');
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });

        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->timestamp('handoff_at')->nullable(); // pidió una persona y nadie ha respondido aún
            $table->unsignedSmallInteger('fallback_count')->default(0); // "no entendí" seguidos
        });

        Schema::table('whatsapp_rules', function (Blueprint $table) {
            $table->string('media_url', 500)->nullable(); // imagen o PDF que acompaña la respuesta
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_rules', fn (Blueprint $table) => $table->dropColumn('media_url'));
        Schema::table('whatsapp_contacts', fn (Blueprint $table) => $table->dropColumn(['handoff_at', 'fallback_count']));
        Schema::dropIfExists('whatsapp_messages');
    }
};

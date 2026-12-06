<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // La columna era enum('instagram','facebook'): se abre para admitir 'whatsapp'.
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // En PostgreSQL ->change() no quita el CHECK del enum original.
            DB::statement('ALTER TABLE social_credentials DROP CONSTRAINT IF EXISTS social_credentials_platform_check');
            DB::statement('ALTER TABLE social_credentials ALTER COLUMN platform TYPE VARCHAR(20)');

            return;
        }

        Schema::table('social_credentials', function (Blueprint $table) {
            $table->string('platform', 20)->change();
        });
    }

    public function down(): void
    {
        //
    }
};

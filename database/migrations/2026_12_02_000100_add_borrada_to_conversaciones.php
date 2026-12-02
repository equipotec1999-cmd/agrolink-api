<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Borrar un chat es personal: solo lo oculta para quien lo borra (la otra persona lo conserva).
 * Si después llega un mensaje nuevo, el chat vuelve a aparecer, pero solo con lo nuevo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversaciones', function (Blueprint $table) {
            $table->timestamp('borrada_comprador_en')->nullable();
            $table->timestamp('borrada_vendedor_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversaciones', function (Blueprint $table) {
            $table->dropColumn(['borrada_comprador_en', 'borrada_vendedor_en']);
        });
    }
};

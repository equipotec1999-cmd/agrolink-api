<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La invitación a moderación ahora la inicia el dueño: primero se crea sin código (la persona
 * aún no acepta) y el código de 6 dígitos se genera cuando la persona acepta en su pantalla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invitaciones_moderador', function (Blueprint $table) {
            $table->string('codigo_hash')->nullable()->change();
            $table->timestamp('expira_en')->nullable()->change();
            $table->timestamp('invitado_en')->nullable();
            $table->timestamp('invitacion_expira_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invitaciones_moderador', function (Blueprint $table) {
            $table->dropColumn(['invitado_en', 'invitacion_expira_en']);
        });
    }
};

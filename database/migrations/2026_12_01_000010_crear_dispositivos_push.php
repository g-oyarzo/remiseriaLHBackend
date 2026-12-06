<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BK-09 / BACK-001 (2026-12-01): tokens de notificaciones push por cuenta.
 * Aditiva: no modifica tablas existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispositivos_push', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cuenta_id')->constrained('cuentas')->cascadeOnDelete();
            $table->enum('plataforma', ['android', 'ios']);
            $table->enum('proveedor', ['expo', 'fcm'])->default('expo');
            $table->string('token', 255)->unique();
            $table->timestamp('ultimo_uso_en')->nullable();
            $table->timestamp('invalidado_en')->nullable();
            $table->timestamps();

            $table->index(['cuenta_id', 'invalidado_en']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispositivos_push');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal des saisies hors-ligne déjà traitées.
 * L'identifiant (uuid) est généré sur l'appareil : si une saisie est renvoyée
 * (coupure pendant l'envoi, double synchronisation), elle n'est pas enregistrée deux fois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->json('resultat')->nullable();
            $table->timestamp('saisi_le')->nullable();   // date de saisie sur l'appareil
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_operations');
    }
};

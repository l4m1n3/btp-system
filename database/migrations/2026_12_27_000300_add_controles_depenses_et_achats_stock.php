<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Qui a changé une dépense en attente : cette personne ne peut pas la valider ensuite.
        Schema::table('depenses', function (Blueprint $table) {
            $table->foreignId('modifie_par')->nullable()->after('saisi_par')->constrained('users')->nullOnDelete();
        });
        // Achat correspondant à une entrée en stock : évite de compter deux fois les matériaux.
        Schema::table('mouvements_stock', function (Blueprint $table) {
            $table->foreignId('depense_id')->nullable()->after('fournisseur_id')->constrained('depenses')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mouvements_stock', fn (Blueprint $table) => $table->dropConstrainedForeignId('depense_id'));
        Schema::table('depenses', fn (Blueprint $table) => $table->dropConstrainedForeignId('modifie_par'));
    }
};

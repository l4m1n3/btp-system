<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devis (DQE) d'un chantier et attachements (constat contradictoire des quantités réalisées).
 * L'avancement d'un chantier = montant réalisé cumulé / montant du devis (pondéré par les montants).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chantier_id')->unique()->constrained('chantiers')->cascadeOnDelete();
            $table->string('intitule')->nullable();
            $table->decimal('taux_tva', 5, 2)->default(19);
            $table->string('fichier_source')->nullable();
            $table->decimal('total_fichier', 15, 2)->nullable(); // total HT lu dans le fichier, pour contrôle
            $table->foreignId('importe_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('devis_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('devis_id')->constrained('devis')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('devis_lignes')->cascadeOnDelete();
            $table->string('type', 10)->default('poste'); // titre | poste
            $table->unsignedTinyInteger('niveau')->default(1);
            $table->string('numero', 30)->nullable();
            $table->text('designation');
            $table->text('description')->nullable();
            $table->string('unite', 20)->nullable();
            $table->decimal('quantite', 15, 3)->nullable(); // null = « PM » (pour mémoire)
            $table->decimal('prix_unitaire', 15, 2)->nullable();
            $table->unsignedInteger('ordre')->default(0);
            $table->timestamps();
            $table->index(['devis_id', 'ordre']);
        });

        Schema::create('attachements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chantier_id')->constrained('chantiers')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->date('date_attachement');
            $table->string('controleur')->nullable();
            $table->text('observations')->nullable();
            $table->string('statut', 20)->default('brouillon')->index(); // brouillon | valide
            $table->decimal('montant_cumule', 15, 2)->nullable();   // figé à la validation
            $table->decimal('montant_periode', 15, 2)->nullable();  // cumul − cumul de l'attachement validé précédent
            $table->decimal('avancement', 6, 2)->nullable();        // %
            $table->foreignId('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('valide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('valide_le')->nullable();
            $table->timestamps();
            $table->unique(['chantier_id', 'numero']);
        });

        Schema::create('attachement_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attachement_id')->constrained('attachements')->cascadeOnDelete();
            $table->foreignId('devis_ligne_id')->constrained('devis_lignes')->cascadeOnDelete();
            $table->decimal('quantite_cumulee', 15, 3)->default(0);
            $table->timestamps();
            $table->unique(['attachement_id', 'devis_ligne_id']);
        });

        // Avancement issu du dernier attachement validé (dénormalisé pour les listes).
        Schema::table('chantiers', function (Blueprint $table) {
            $table->decimal('avancement_attachement', 6, 2)->nullable()->after('budget');
        });
    }

    public function down(): void
    {
        Schema::table('chantiers', fn (Blueprint $table) => $table->dropColumn('avancement_attachement'));
        Schema::dropIfExists('attachement_lignes');
        Schema::dropIfExists('attachements');
        Schema::dropIfExists('devis_lignes');
        Schema::dropIfExists('devis');
    }
};

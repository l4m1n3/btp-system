<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chaîne de facturation : devis (TVA du marché) → avenants → attachement validé → décompte.
 * Le devis initial n'est jamais réécrit : les avenants signés s'y ajoutent au calcul.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('avenants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marche_id')->constrained('marches')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->date('date_avenant');
            $table->string('objet')->nullable();
            $table->decimal('montant_ht', 15, 2)->default(0); // en plus ou en moins ; figé à la signature
            $table->integer('delai_jours')->default(0);       // prolongation (ou réduction)
            $table->string('statut', 20)->default('brouillon')->index();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('signe_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('signe_le')->nullable();
            $table->timestamps();
            $table->unique(['marche_id', 'numero']);
        });

        // Poste ajouté au devis par un avenant (prix nouveau).
        Schema::table('devis_lignes', function (Blueprint $table) {
            $table->foreignId('avenant_id')->nullable()->after('devis_id')->constrained('avenants')->restrictOnDelete();
        });

        Schema::create('avenant_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('avenant_id')->constrained('avenants')->cascadeOnDelete();
            $table->foreignId('devis_id')->constrained('devis')->restrictOnDelete();
            $table->foreignId('devis_ligne_id')->nullable()->constrained('devis_lignes')->nullOnDelete(); // vide = prix nouveau pas encore signé
            $table->foreignId('parent_id')->nullable()->constrained('devis_lignes')->nullOnDelete();      // chapitre du prix nouveau
            $table->boolean('prix_nouveau')->default(false);
            $table->string('numero', 30)->nullable();
            $table->text('designation');
            $table->string('unite', 20)->nullable();
            $table->decimal('quantite', 15, 3);          // quantité ajoutée (négative = retirée)
            $table->decimal('prix_unitaire', 15, 2);
            $table->timestamps();
        });

        Schema::table('attachements', function (Blueprint $table) {
            $table->json('avenants_ids')->nullable()->after('avancement');    // avenants pris en compte à la validation
            $table->string('motif_depassement', 500)->nullable()->after('observations');
        });

        Schema::table('decomptes', function (Blueprint $table) {
            $table->foreignId('attachement_id')->nullable()->after('marche_id')->constrained('attachements')->restrictOnDelete();
        });

        // Les devis étaient créés à 19 % quel que soit le marché. On aligne ceux qui ne sont pas encore figés ;
        // les autres sont signalés dans l'onglet Devis, pour ne pas changer un document déjà signé.
        $devis = DB::table('devis')->join('chantiers', 'chantiers.id', '=', 'devis.chantier_id')->join('marches', 'marches.id', '=', 'chantiers.marche_id')
            ->whereColumn('devis.taux_tva', '!=', 'marches.taux_tva')
            ->whereNotExists(fn ($q) => $q->from('attachements')->whereColumn('attachements.chantier_id', 'chantiers.id')->where('attachements.statut', 'valide'))
            ->get(['devis.id', 'marches.taux_tva']);
        foreach ($devis as $d) {
            DB::table('devis')->where('id', $d->id)->update(['taux_tva' => $d->taux_tva]);
        }
    }

    public function down(): void
    {
        Schema::table('decomptes', fn (Blueprint $table) => $table->dropConstrainedForeignId('attachement_id'));
        Schema::table('attachements', fn (Blueprint $table) => $table->dropColumn(['avenants_ids', 'motif_depassement']));
        Schema::dropIfExists('avenant_lignes');
        Schema::table('devis_lignes', fn (Blueprint $table) => $table->dropConstrainedForeignId('avenant_id'));
        Schema::dropIfExists('avenants');
    }
};

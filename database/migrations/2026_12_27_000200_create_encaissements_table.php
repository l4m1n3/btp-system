<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un décompte peut être payé en plusieurs fois : chaque encaissement est enregistré séparément.
 * decomptes.montant_paye et date_paiement restent tenus à jour (cumul et dernier encaissement).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encaissements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('decompte_id')->constrained('decomptes')->restrictOnDelete();
            $table->date('date_encaissement')->index();
            $table->decimal('montant', 15, 2);
            $table->string('mode_paiement', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->foreignId('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::table('decomptes', function (Blueprint $table) {
            $table->decimal('net_a_payer', 15, 2)->nullable()->after('montant_ht'); // TTC, retenues déduites
        });

        // Reprise de l'existant.
        $lignes = DB::table('decomptes')->join('marches', 'marches.id', '=', 'decomptes.marche_id')
            ->select('decomptes.*', 'marches.taux_tva', 'marches.taux_retenue_garantie')->orderBy('decomptes.id')->get();
        foreach ($lignes as $d) {
            $paye = (float) $d->montant_paye;
            $net = round((float) $d->montant_ht * (1 + (float) $d->taux_tva / 100) * (1 - (float) $d->taux_retenue_garantie / 100));
            $maj = ['net_a_payer' => $net];
            if ($paye > 0) {
                DB::table('encaissements')->insert([
                    'decompte_id' => $d->id, 'date_encaissement' => $d->date_paiement ?? $d->date_decompte, 'montant' => $paye,
                    'reference' => 'Reprise', 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($d->statut !== 'rejete') {
                    // Payé au moins à hauteur du HT : considéré comme soldé. En dessous : paiement partiel.
                    $maj = $paye >= (float) $d->montant_ht
                        ? ['net_a_payer' => $paye, 'statut' => 'paye']
                        : ['net_a_payer' => $net, 'statut' => 'partiel'];
                }
            }
            DB::table('decomptes')->where('id', $d->id)->update($maj);
        }
    }

    public function down(): void
    {
        DB::table('decomptes')->where('statut', 'partiel')->update(['statut' => 'paye']);
        Schema::table('decomptes', fn (Blueprint $table) => $table->dropColumn('net_a_payer'));
        Schema::dropIfExists('encaissements');
    }
};

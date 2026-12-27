<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attachements multi-sites : un devis peut couvrir plusieurs sites (ex. deux puits du même lot).
 * Les quantités exécutées sont alors constatées par site et le cumul est leur somme.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devis_sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('devis_id')->constrained('devis')->cascadeOnDelete();
            $table->string('nom', 60);
            $table->unsignedInteger('ordre')->default(0);
            $table->timestamps();
            $table->unique(['devis_id', 'nom']);
        });

        Schema::table('attachement_lignes', function (Blueprint $table) {
            $table->json('quantites_sites')->nullable()->after('quantite_cumulee'); // devis_site_id => quantité cumulée du site
            $table->text('observation')->nullable()->after('quantites_sites');      // remarque du contrôleur sur le poste
        });
    }

    public function down(): void
    {
        Schema::table('attachement_lignes', fn (Blueprint $table) => $table->dropColumn(['quantites_sites', 'observation']));
        Schema::dropIfExists('devis_sites');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Répartition du salaire entre les chantiers, au prorata des jours pointés sur chacun. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bulletin_imputations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bulletin_id')->constrained('bulletins')->cascadeOnDelete();
            $table->foreignId('chantier_id')->nullable()->constrained('chantiers')->restrictOnDelete(); // vide = siège
            $table->decimal('jours', 6, 2);
            $table->timestamps();
        });
        Schema::table('bulletins', function (Blueprint $table) {
            $table->boolean('imputation_manuelle')->default(false)->after('chantier_id');
        });
        // Une seule dépense de salaires par période et par chantier, même en cas de double clôture.
        Schema::table('depenses', function (Blueprint $table) {
            $table->string('cle_source', 80)->nullable()->unique()->after('source_id');
        });
    }

    public function down(): void
    {
        Schema::table('depenses', function (Blueprint $table) {
            $table->dropUnique(['cle_source']);
            $table->dropColumn('cle_source');
        });
        Schema::table('bulletins', fn (Blueprint $table) => $table->dropColumn('imputation_manuelle'));
        Schema::dropIfExists('bulletin_imputations');
    }
};

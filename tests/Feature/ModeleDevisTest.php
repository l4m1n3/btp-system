<?php

use App\Enums\Role;
use App\Models\Chantier;
use App\Services\Devis\ImportDevis;
use App\Services\Devis\LecteurDevis;

it("propose un modèle de devis que l'import relit sans retouche", function () {
    $direction = utilisateur(Role::Direction);
    $chantier = Chantier::factory()->create(['nom' => 'Château d\'eau de Dosso', 'localisation' => 'Dosso']);

    $reponse = $this->actingAs($direction)->get(route('chantiers.devis.modele', $chantier))->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $fichier = tempnam(sys_get_temp_dir(), 'modele').'.xlsx';
    file_put_contents($fichier, $reponse->streamedContent());

    $blocs = app(LecteurDevis::class)->lire($fichier);

    expect($blocs)->toHaveCount(1);                      // l'onglet « Mode d'emploi » est ignoré
    $bloc = $blocs[0];
    expect($bloc['titre'])->toContain('Château d\'eau de Dosso')
        ->and($bloc['nb_postes'])->toBe(8)
        ->and($bloc['total_calcule'])->toEqual(7_070_000)
        ->and($bloc['total_fichier'])->toEqual(7_070_000)
        ->and($bloc['avertissements'])->toBe([])
        ->and($bloc['a_quantites_realisees'])->toBeFalse();

    $titres = collect($bloc['lignes'])->where('type', 'titre');
    expect($titres->pluck('numero')->all())->toBe(['1', '2', '3', '3.1', '3.2'])
        ->and(collect($bloc['lignes'])->firstWhere('numero', '2.3')['pm'])->toBeTrue()
        ->and(collect($bloc['lignes'])->firstWhere('numero', '3.1.1')['niveau'])->toBe(3);

    $devis = app(ImportDevis::class)->importer($chantier, [['bloc' => $bloc, 'coefficient' => 1]], $direction, 'modele.xlsx', false);
    expect((float) $devis->totalHt())->toEqual(7_070_000.0);
    @unlink($fichier);
});

it('réserve le modèle de devis à ceux qui importent les devis', function () {
    $chantier = Chantier::factory()->create();
    $this->actingAs(utilisateur(Role::ChefChantier, []))->get(route('chantiers.devis.modele', $chantier))->assertForbidden();
    $this->actingAs(utilisateur(Role::Direction))->get(route('chantiers.devis.import', $chantier))->assertOk()->assertSee('Télécharger le modèle de devis');
});

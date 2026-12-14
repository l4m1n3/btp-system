<?php

use App\Enums\Role;
use App\Models\Article;
use App\Models\Avance;
use App\Models\Chantier;
use App\Models\Conge;
use App\Models\Depense;
use App\Models\Employe;
use App\Models\Materiel;
use App\Models\PeriodePaie;
use App\Models\Pointage;
use App\Models\User;
use Illuminate\Support\Str;

/** Saisie hors-ligne pour les profils de bureau (coupures réseau et électricité). */
function sync(User $u, string $type, array $payload)
{
    return test()->actingAs($u)->postJson('/hors-ligne/sync', ['uuid' => (string) Str::uuid(), 'type' => $type, 'payload' => json_encode($payload)]);
}

it('ouvre la saisie hors-ligne à tous les profils', function (string $role) {
    $u = utilisateur($role);
    $this->actingAs($u)->get('/terrain')->assertOk()->assertSee('Saisie hors-ligne');
    $this->actingAs($u)->getJson('/hors-ligne/references')->assertOk()->assertJsonStructure(['utilisateur' => ['droits'], 'chantiers', 'employes', 'materiels', 'depenses_a_valider', 'conges_en_attente']);
})->with(['admin', 'direction', 'comptable', 'chef_chantier', 'rh', 'logistique']);

it('liste toutes les pages du menu de l\'utilisateur pour la consultation hors-ligne', function () {
    $this->actingAs(utilisateur(Role::Rh))->get('/profil')->assertOk()
        ->assertSee('data-urls="/,/terrain,', false)->assertSee('/pointage')->assertSee('/conges')->assertDontSee('/utilisateurs,', false);
});

it('permet au comptable de valider et rejeter des dépenses hors-ligne', function () {
    $comptable = utilisateur(Role::Comptable);
    [$a, $b] = Depense::factory()->count(2)->create(['statut' => 'en_attente']);

    $this->actingAs($comptable)->getJson('/hors-ligne/references')->assertJsonCount(2, 'depenses_a_valider');
    sync($comptable, 'depense_decision', ['depense_id' => $a->id, 'decision' => 'valider'])->assertCreated();
    sync($comptable, 'depense_decision', ['depense_id' => $b->id, 'decision' => 'rejeter'])->assertUnprocessable()->assertJsonValidationErrors('motif');
    sync($comptable, 'depense_decision', ['depense_id' => $b->id, 'decision' => 'rejeter', 'motif' => 'Sans pièce'])->assertCreated();
    // Déjà traitée en ligne par un collègue entre-temps : refusée proprement.
    sync($comptable, 'depense_decision', ['depense_id' => $a->id, 'decision' => 'valider'])->assertUnprocessable();

    expect($a->fresh()->statut->value)->toBe('validee')->and($b->fresh()->statut->value)->toBe('rejetee');
    sync(utilisateur(Role::ChefChantier), 'depense_decision', ['depense_id' => $a->id, 'decision' => 'valider'])->assertForbidden();
});

it('permet aux RH : pointage du siège et des chantiers, congés, avances', function () {
    $rh = utilisateur(Role::Rh);
    $chantier = Chantier::factory()->create();
    $surChantier = Employe::factory()->create(['chantier_id' => $chantier->id]);
    $auSiege = Employe::factory()->create(['chantier_id' => null]);

    $refs = $this->actingAs($rh)->getJson('/hors-ligne/references')->assertOk();
    expect($refs->json('utilisateur.siege'))->toBeTrue()->and($refs->json('chantiers.0.employes'))->toHaveCount(1)->and($refs->json('employes'))->toHaveCount(2);

    sync($rh, 'pointage', ['chantier_id' => 'siege', 'date' => today()->toDateString(), 'pointages' => [['employe_id' => $auSiege->id, 'present' => true]]])->assertCreated();
    sync($rh, 'pointage', ['chantier_id' => $chantier->id, 'date' => today()->toDateString(), 'pointages' => [['employe_id' => $surChantier->id, 'present' => false, 'observation' => 'Malade']]])->assertCreated();
    expect(Pointage::where('employe_id', $auSiege->id)->value('chantier_id'))->toBeNull();

    sync($rh, 'conge', ['employe_id' => $surChantier->id, 'type' => 'maladie', 'date_debut' => today()->toDateString(), 'date_fin' => today()->addDays(2)->toDateString()])->assertCreated();
    sync($rh, 'conge', ['employe_id' => $surChantier->id, 'type' => 'permission', 'date_debut' => today()->addDay()->toDateString(), 'date_fin' => today()->addDay()->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors('date_debut');
    sync($rh, 'conge_decision', ['conge_id' => Conge::first()->id, 'approuve' => true])->assertCreated();
    expect(Conge::first()->statut->value)->toBe('approuve');

    PeriodePaie::create(['mois' => now()->subMonth()->format('Y-m'), 'statut' => 'cloturee']);
    sync($rh, 'avance', ['employe_id' => $auSiege->id, 'date_avance' => today()->toDateString(), 'montant' => 25000, 'periode_retenue' => now()->subMonth()->format('Y-m')])->assertUnprocessable();
    sync($rh, 'avance', ['employe_id' => $auSiege->id, 'date_avance' => today()->toDateString(), 'montant' => 25000, 'periode_retenue' => now()->format('Y-m')])->assertCreated();
    expect(Avance::count())->toBe(1);

    sync(utilisateur(Role::ChefChantier), 'pointage', ['chantier_id' => 'siege', 'date' => today()->toDateString(), 'pointages' => [['employe_id' => $auSiege->id, 'present' => true]]])->assertForbidden();
});

it('permet à la logistique : entrée, inventaire, état, affectation et maintenance du matériel', function () {
    $log = utilisateur(Role::Logistique);
    $chantier = Chantier::factory()->create();
    $article = Article::create(['code' => 'C1', 'designation' => 'Ciment', 'unite' => 'sac']);
    $engin = Materiel::create(['code' => 'PEL-01', 'designation' => 'Pelleteuse', 'type' => 'engin']);

    sync($log, 'entree_stock', ['article_id' => $article->id, 'quantite' => 100, 'prix_unitaire' => 5000, 'date_mouvement' => today()->toDateString()])->assertCreated();
    sync($log, 'inventaire', ['article_id' => $article->id, 'quantite' => -3, 'date_mouvement' => today()->toDateString()])->assertCreated();
    expect((float) $article->fresh()->stock_actuel)->toBe(97.0);

    sync($log, 'materiel_affectation', ['materiel_id' => $engin->id, 'chantier_id' => $chantier->id, 'date_debut' => today()->toDateString()])->assertCreated();
    sync($log, 'materiel_etat', ['materiel_id' => $engin->id, 'etat' => 'en_panne'])->assertCreated();
    sync($log, 'maintenance', ['materiel_id' => $engin->id, 'date_maintenance' => today()->toDateString(), 'type' => 'corrective', 'description' => 'Flexible', 'cout' => 80000, 'etat_apres' => 'disponible', 'creer_depense' => true])->assertCreated();

    $engin->refresh();
    expect($engin->etat->value)->toBe('affecte')            // réparé, toujours sur le chantier
        ->and($engin->maintenances()->count())->toBe(1)
        ->and(Depense::where('chantier_id', $chantier->id)->where('montant', 80000)->exists())->toBeTrue();

    sync($log, 'materiel_affectation', ['materiel_id' => $engin->id, 'chantier_id' => null, 'date_debut' => today()->toDateString()])->assertCreated();
    expect($engin->fresh()->chantier_id)->toBeNull();
    sync(utilisateur(Role::Comptable), 'entree_stock', ['article_id' => $article->id, 'quantite' => 1, 'prix_unitaire' => 1, 'date_mouvement' => today()->toDateString()])->assertForbidden();
});

it('garde le même comportement sur les écrans RH et Matériel (règles partagées)', function () {
    $rh = utilisateur(Role::Rh);
    $employe = Employe::factory()->create();
    $this->actingAs($rh);

    $form = ['employe_id' => $employe->id, 'type' => 'conge_annuel', 'date_debut' => today()->toDateString(), 'date_fin' => today()->addDays(5)->toDateString(), 'motif' => '', 'approuver' => true];
    Livewire\Livewire::test(App\Livewire\Rh\Conges::class)->set('form', $form)->call('enregistrer')->assertHasNoErrors();
    Livewire\Livewire::test(App\Livewire\Rh\Conges::class)->set('form', $form)->call('enregistrer')->assertHasErrors('form.date_debut');
    Livewire\Livewire::test(App\Livewire\Rh\Conges::class)->set('form', [...$form, 'date_fin' => today()->subDay()->toDateString()])->call('enregistrer')->assertHasErrors('form.date_fin');
    expect(Conge::first()->statut->value)->toBe('approuve');

    PeriodePaie::create(['mois' => now()->format('Y-m'), 'statut' => 'cloturee']);
    Livewire\Livewire::test(App\Livewire\Rh\Avances::class)
        ->set('form', ['employe_id' => $employe->id, 'date_avance' => today()->toDateString(), 'montant' => 1000, 'motif' => '', 'periode_retenue' => now()->format('Y-m')])
        ->call('enregistrer')->assertHasErrors('form.periode_retenue');

    $this->actingAs(utilisateur(Role::Logistique));
    $chantier = Chantier::factory()->create();
    $engin = Materiel::create(['code' => 'CAM-01', 'designation' => 'Camion', 'type' => 'vehicule']);
    Livewire\Livewire::test(App\Livewire\Logistique\Materiels::class)
        ->set('materielId', $engin->id)->set('affectation', ['chantier_id' => $chantier->id, 'date_debut' => today()->toDateString()])->call('affecter')->assertHasNoErrors()
        ->call('changerEtat', $engin->id, 'en_panne')
        ->set('affectation', ['chantier_id' => $chantier->id, 'date_debut' => today()->toDateString()])->call('affecter')->assertHasErrors('affectation.chantier_id')
        ->set('maintenance', ['date_maintenance' => today()->toDateString(), 'type' => 'corrective', 'description' => 'Pneu', 'cout' => 0, 'etat_apres' => 'disponible', 'creer_depense' => false])
        ->call('enregistrerMaintenance')->assertHasNoErrors()
        ->call('liberer', $engin->id);
    expect($engin->fresh()->etat->value)->toBe('disponible')->and($engin->fresh()->chantier_id)->toBeNull();
});

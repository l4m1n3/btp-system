<?php

use App\Enums\Role;
use App\Enums\StatutDecompte;
use App\Livewire\Chantiers\Attachement as PageAttachement;
use App\Livewire\Chantiers\Show as FicheChantier;
use App\Livewire\Marches\Avenant as PageAvenant;
use App\Livewire\Marches\Show as FicheMarche;
use App\Models\Avenant;
use App\Models\Chantier;
use App\Models\Marche;
use App\Services\AvenantService;
use App\Services\DecompteService;
use App\Services\Devis\AttachementService;
use App\Services\Devis\ExportAttachement;
use App\Services\Devis\ImportDevis;
use App\Services\TableauDeBordService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/** Chantier avec un devis de 1 000 000 HT : 1.1 Fouilles 100 × 5 000, 2.1 Béton 10 × 50 000. */
function chantierFacture(array $marche = []): Chantier
{
    $m = Marche::factory()->create(['montant_ht' => 1_000_000, 'taux_tva' => 19, 'taux_retenue_garantie' => 5, 'statut' => 'en_cours', 'date_fin_prevue' => '2027-01-31', ...$marche]);
    $c = Chantier::factory()->create(['marche_id' => $m->id]);
    $titre = fn ($n, $d) => ['type' => 'titre', 'niveau' => 1, 'parent' => null, 'numero' => $n, 'designation' => $d, 'description' => null, 'unite' => null, 'quantite' => null, 'prix_unitaire' => null];
    $poste = fn ($p, $n, $d, $q, $pu) => ['type' => 'poste', 'niveau' => 2, 'parent' => $p, 'numero' => $n, 'designation' => $d, 'description' => null, 'unite' => 'm3', 'quantite' => $q, 'prix_unitaire' => $pu];
    app(ImportDevis::class)->importer($c, [['bloc' => ['titre' => 'Lot', 'feuille' => 'F', 'total_fichier' => null, 'lignes' => [
        $titre('1', 'TERRASSEMENT'), $poste(0, '1.1', 'Fouilles', 100.0, 5000.0), $titre('2', 'BETON'), $poste(2, '2.1', 'Béton', 10.0, 50000.0),
    ]]]], utilisateur(Role::Direction));

    return $c->fresh();
}

function posteDevis(Chantier $c, string $numero)
{
    return $c->devis->postes()->where('numero', $numero)->firstOrFail();
}

/** Attachement validé avec les quantités cumulées [numéro => quantité]. */
function attacher(Chantier $c, array $quantites, ?string $motif = null)
{
    $service = app(AttachementService::class);
    $u = utilisateur(Role::Direction);
    $att = $service->nouveau($c->fresh(), $u);
    $q = collect($quantites)->mapWithKeys(fn ($v, $n) => [posteDevis($c, $n)->id => $v])->all();
    $service->enregistrer($att, $q, ['date_attachement' => now()->toDateString(), 'motif_depassement' => $motif]);
    $service->valider($att->fresh(), $u);

    return $att->fresh();
}

// ───────────── TVA du marché ─────────────

it('reprend la TVA du marché dans le devis importé, corrigeable jusqu\'au premier décompte', function () {
    $c = chantierFacture(['taux_tva' => 0]);
    expect((float) $c->devis->taux_tva)->toEqual(0.0);

    $c->devis->update(['taux_tva' => 19]);
    $att = attacher($c, ['1.1' => 50]);
    expect(fn () => app(DecompteService::class)->genererDepuisAttachement($att))->toThrow(ValidationException::class, 'TVA');

    $page = Livewire::actingAs(utilisateur(Role::Direction))->test(FicheChantier::class, ['chantier' => $c])->set('onglet', 'devis')
        ->assertSee('Reprendre la TVA du marché')->call('changerTva', '0')->assertDontSee('Reprendre la TVA du marché');
    app(DecompteService::class)->genererDepuisAttachement($att);
    $page->call('changerTva', '18');
    expect((float) $c->devis->fresh()->taux_tva)->toEqual(0.0);
});

it('aligne la TVA des anciens devis non figés et laisse les autres', function () {
    $libre = chantierFacture(['taux_tva' => 0]);
    $fige = chantierFacture(['taux_tva' => 0]);
    attacher($fige, ['1.1' => 10]);
    DB::table('devis')->update(['taux_tva' => 19]);
    $migration = require database_path('migrations/2026_12_27_000400_create_avenants_et_lien_decompte.php');
    $migration->down();
    $migration->up();

    expect((float) $libre->devis->fresh()->taux_tva)->toEqual(0.0)->and((float) $fige->devis->fresh()->taux_tva)->toEqual(19.0);
});

// ───────────── Décompte depuis l'attachement ─────────────

it('génère le décompte de la période depuis chaque attachement validé, une seule fois', function () {
    $c = chantierFacture();
    $direction = utilisateur(Role::Direction);
    $a1 = attacher($c, ['1.1' => 40]);                 // 200 000
    $a2 = attacher($c, ['1.1' => 100, '2.1' => 2]);    // + 400 000

    $page = Livewire::actingAs($direction)->test(FicheMarche::class, ['marche' => $c->marche])->assertSee('Attachements validés à facturer')
        ->call('genererDecompte', $a1->id)->call('genererDecompte', $a2->id)->assertDontSee('Attachements validés à facturer');
    [$d1, $d2] = $c->marche->decomptes()->get()->all();
    expect((float) $d1->montant_ht)->toEqual(200_000.0)->and((float) $d2->montant_ht)->toEqual(400_000.0)
        ->and((float) $d2->net_a_payer)->toEqual(round(400_000 * 1.19 * 0.95));

    expect(fn () => app(DecompteService::class)->genererDepuisAttachement($a1))->toThrow(ValidationException::class, 'déjà facturé');
    expect(fn () => app(AttachementService::class)->annulerValidation($a2))->toThrow(ValidationException::class, 'appuie sur cet attachement');

    // Le montant d'un décompte lié est celui de l'attachement.
    $page->call('modifierDecompte', $d1->id)->set('decompte.montant_ht', 250_000)->call('enregistrerDecompte')->assertHasErrors('decompte.montant_ht');

    // Rejeté : l'attachement redevient facturable, et l'ancien décompte ne peut pas revenir en double.
    $page->call('modifierDecompte', $d2->id)->set('decompte.statut', 'rejete')->call('enregistrerDecompte')->assertHasNoErrors()->assertSee('Attachements validés à facturer');
    $page->call('genererDecompte', $a2->id);
    $page->call('modifierDecompte', $d2->id)->set('decompte.statut', 'soumis')->call('enregistrerDecompte')->assertHasErrors();
    expect($c->marche->fresh()->montant_facture)->toEqual(600_000.0);
});

it('génère depuis la page de l\'attachement et réserve l\'action à la direction', function () {
    $chef = utilisateur(Role::ChefChantier);
    $c = chantierFacture();
    $c->update(['chef_chantier_id' => $chef->id]);
    $att = attacher($c, ['1.1' => 40]);

    Livewire::actingAs($chef)->test(PageAttachement::class, ['chantier' => $c, 'attachement' => $att])->assertDontSee('Générer le décompte')->call('genererDecompte')->assertForbidden();
    Livewire::actingAs(utilisateur(Role::Direction))->test(PageAttachement::class, ['chantier' => $c, 'attachement' => $att])->call('genererDecompte')->assertRedirect(route('marches.show', $c->marche_id));
    expect($att->fresh()->decompteActif()->statut)->toBe(StatutDecompte::Soumis);
});

it('refuse de facturer au-delà du marché et rattache un ancien décompte à son attachement', function () {
    $c = chantierFacture();
    $att = attacher($c, ['1.1' => 40]);
    $ancien = $c->marche->decomptes()->create(['numero' => 1, 'date_decompte' => now(), 'montant_ht' => 210_000, 'net_a_payer' => 210_000, 'statut' => 'soumis']);

    $page = Livewire::actingAs(utilisateur(Role::Direction))->test(FicheMarche::class, ['marche' => $c->marche])
        ->call('nouveauDecompte')->set('decompte.montant_ht', 109_000_000)->call('enregistrerDecompte')->assertHasErrors('decompte.montant_ht');
    $page->call('modifierDecompte', $ancien->id)->set('decompte.attachement_id', $att->id)->call('enregistrerDecompte')->assertHasNoErrors();
    expect((float) $ancien->fresh()->montant_ht)->toEqual(210_000.0)->and($att->fresh()->decompteActif()->id)->toBe($ancien->id);
});

// ───────────── Avenants ─────────────

it('demande un avenant ou un motif pour valider un dépassement', function () {
    $c = chantierFacture();
    expect(fn () => attacher($c, ['1.1' => 250]))->toThrow(ValidationException::class, 'dépassent le devis');
    expect(fn () => attacher($c, ['1.1' => 250], 'court'))->toThrow(ValidationException::class);
    expect(attacher($c, ['1.1' => 110], 'Terrain plus dur que prévu')->estValide())->toBeTrue();
    $this->actingAs(utilisateur(Role::Direction))->get(route('pdf.attachement', [$c, $c->attachements()->first()]))->assertOk();
});

it('prépare un avenant depuis les dépassements, puis facture après signature', function () {
    $c = chantierFacture();
    $direction = utilisateur(Role::Direction);
    $service = app(AttachementService::class);
    $a1 = attacher($c, ['1.1' => 100, '2.1' => 10]); // 100 %
    app(DecompteService::class)->genererDepuisAttachement($a1);

    $a2 = $service->nouveau($c->fresh(), $direction);
    $page = Livewire::actingAs($direction)->test(PageAttachement::class, ['chantier' => $c, 'attachement' => $a2])
        ->set('quantites.'.posteDevis($c, '1.1')->id, '150')->assertSee('Préparer un avenant')
        ->call('valider')->assertHasErrors('motif_depassement')
        ->call('preparerAvenant');
    $avenant = Avenant::sole();
    $page->assertRedirect(route('marches.avenant', [$c->marche_id, $avenant]));
    $page->call('preparerAvenant'); // pas de doublon
    expect(Avenant::count())->toBe(1)->and((float) $avenant->montant_ht)->toEqual(250_000.0)
        ->and($c->marche->fresh()->montant_total_ht)->toEqual(1_000_000.0); // pas signé : ne compte pas

    Livewire::actingAs($direction)->test(PageAvenant::class, ['marche' => $c->marche, 'avenant' => $avenant])
        ->set('delai_jours', '30')->call('signer')->assertHasNoErrors()->assertSee('Remettre en brouillon');
    $m = $c->marche->fresh();
    expect($m->montant_total_ht)->toEqual(1_250_000.0)->and($m->date_fin_revisee->toDateString())->toBe('2027-03-02')
        ->and($c->fresh()->avancement)->toEqual(80.0)                                    // 1 000 000 / 1 250 000
        ->and((float) posteDevis($c, '1.1')->quantite)->toEqual(100.0)                   // devis initial intact
        ->and(app(TableauDeBordService::class)->pour($direction)['marches']['par_statut']['en_cours']['montant'])->toEqual(1_250_000.0);

    $service->valider($a2->fresh(), $direction);
    $d = app(DecompteService::class)->genererDepuisAttachement($a2->fresh());
    expect((float) $d->montant_ht)->toEqual(250_000.0)->and($m->fresh()->taux_facturation)->toEqual(100.0);

    // L'attachement n°1, validé avant l'avenant, garde ses quantités d'origine.
    $f = fn ($a) => app(ExportAttachement::class)->generer($c->fresh(), $a->fresh())->getActiveSheet();
    expect($f($a1)->getCell('D8')->getValue())->toEqual(100)->and($f($a2)->getCell('D8')->getValue())->toEqual(150);
    expect(fn () => app(AvenantService::class)->annulerSignature($avenant->fresh()))->toThrow(ValidationException::class);
    foreach ([['chantiers.show', ['chantier' => $c, 'onglet' => 'devis']], ['marches.show', $m], ['marches.index', []], ['pdf.attachement', [$c, $a2]], ['chantiers.attachement', [$c, $a1]]] as [$route, $p]) {
        $this->actingAs($direction)->get(route($route, $p))->assertOk();
    }
});

it('ajoute un prix nouveau dans son chapitre, retire des quantités et s\'annule proprement', function () {
    $c = chantierFacture();
    $direction = utilisateur(Role::Direction);
    $s = app(AvenantService::class);
    $av = $s->creer($c->marche, $direction, 'Prix nouveaux');
    $terrassement = $c->devis->lignes()->where('numero', '1')->first();

    Livewire::actingAs($direction)->test(PageAvenant::class, ['marche' => $c->marche, 'avenant' => $av])
        ->set('ligne.type', 'nouveau')->set('ligne.parent_id', $terrassement->id)->set('ligne.numero', 'PN1')->set('ligne.designation', 'Déroctage')
        ->set('ligne.unite', 'm3')->set('ligne.quantite', '12,5')->set('ligne.prix_unitaire', '20 000')->call('ajouterLigne')->assertHasNoErrors()
        ->set('ligne.type', 'quantite')->set('ligne.devis_ligne_id', posteDevis($c, '2.1')->id)->set('ligne.quantite', '-4')->call('ajouterLigne')->assertHasNoErrors()
        ->assertSee('Déroctage')->call('signer');

    $devis = $c->devis()->first()->appliquerAvenants();
    expect((float) $av->fresh()->montant_ht)->toEqual(50_000.0)                          // + 250 000 − 200 000
        ->and($devis->lignes->pluck('numero')->all())->toBe(['1', '1.1', 'PN1', '2', '2.1'])
        ->and($devis->totalHt())->toEqual(1_050_000.0)->and($devis->estVerrouille())->toBeTrue();

    // Retirer plus que le devis est refusé.
    $trop = $s->creer($c->marche, $direction, 'Trop');
    $s->ajouterQuantite($trop, posteDevis($c, '2.1'), -7);
    expect(fn () => $s->signer($trop, $direction))->toThrow(ValidationException::class, 'négative');

    $s->annulerSignature($av->fresh());
    expect($c->devis()->first()->totalHt())->toEqual(1_000_000.0)->and($c->devis->lignes()->count())->toBe(4)->and($av->lignes()->count())->toBe(2);
});

it('refuse un avenant qui passerait sous le montant facturé et réserve sa gestion à la direction', function () {
    $c = chantierFacture();
    $direction = utilisateur(Role::Direction);
    app(DecompteService::class)->genererDepuisAttachement(attacher($c, ['1.1' => 100, '2.1' => 10]));
    $av = app(AvenantService::class)->creer($c->marche, $direction, 'Moins-value');
    $av->update(['montant_ht' => -100_000]);
    expect(fn () => app(AvenantService::class)->signer($av, $direction))->toThrow(ValidationException::class, 'déjà facturé');

    $autre = chantierFacture();
    expect(fn () => app(AvenantService::class)->ajouterQuantite($av, posteDevis($autre, '1.1'), 5))->toThrow(ValidationException::class);
    Livewire::actingAs(utilisateur(Role::Comptable))->test(PageAvenant::class, ['marche' => $c->marche, 'avenant' => $av])->assertOk()->call('signer')->assertForbidden();
    $this->actingAs(utilisateur(Role::ChefChantier))->get(route('marches.avenant', [$c->marche, $av]))->assertForbidden();
});

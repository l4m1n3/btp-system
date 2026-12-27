<?php

use App\Enums\Role;
use App\Enums\TypeLignePaie;
use App\Livewire\Paie\Periode;
use App\Livewire\Rh\Conges;
use App\Livewire\Rh\Pointage as PagePointage;
use App\Models\Avance;
use App\Models\Chantier;
use App\Models\Conge;
use App\Models\Depense;
use App\Models\Employe;
use App\Models\PeriodePaie;
use App\Models\Pointage;
use App\Services\PaieService;
use App\Services\TableauDeBordService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-02 12:00:00');
    $this->paie = app(PaieService::class);
    $this->periode = $this->paie->ouvrirPeriode('2026-11');
    $this->a = Chantier::factory()->create(['nom' => 'Chantier A']);
    $this->b = Chantier::factory()->create(['nom' => 'Chantier B']);
});

afterEach(fn () => Carbon::setTestNow());

function pointer(Employe $e, ?Chantier $c, array $jours, bool $present = true, string $mois = '2026-11'): void
{
    foreach ($jours as $j) {
        Pointage::create(['employe_id' => $e->id, 'chantier_id' => $c?->id, 'date_pointage' => sprintf('%s-%02d', $mois, $j), 'present' => $present]);
    }
}

function bulletinDe(Employe $e)
{
    return $e->bulletins()->with(['imputations.chantier', 'chantier'])->latest('id')->first();
}

// ───────────── Répartition selon le pointage ─────────────

it('répartit le salaire entre les chantiers selon les jours pointés, au franc près', function () {
    $e = Employe::factory()->create(['salaire_base' => 100_000, 'chantier_id' => $this->b->id]);
    pointer($e, $this->a, range(2, 11));   // 10 jours sur A
    pointer($e, $this->b, range(12, 26));  // 15 jours sur B
    pointer($e, null, range(27, 30));      // 4 jours au siège
    $sansPointage = Employe::factory()->create(['salaire_base' => 60_000, 'chantier_id' => $this->a->id]);

    $this->paie->generer($this->periode);
    $parts = bulletinDe($e)->ventilation()->pluck('montant', 'nom');
    expect($parts->all())->toEqual(['Chantier B' => 51_724.0, 'Chantier A' => 34_483.0, 'Siège' => 13_793.0])
        ->and($parts->sum())->toEqual(100_000.0)
        ->and(bulletinDe($sansPointage)->ventilation()->pluck('montant', 'nom')->all())->toEqual(['Chantier A' => 60_000.0]);

    $this->paie->cloturer($this->periode, utilisateur(Role::Comptable));
    $d = Depense::where('source_type', PeriodePaie::class)->get();
    expect($d)->toHaveCount(3)->and($d->sum('montant'))->toEqual(160_000.0)
        ->and((float) $d->firstWhere('chantier_id', $this->a->id)->montant)->toEqual(94_483.0);
});

it('conserve une répartition saisie à la main jusqu\'au retour au pointage', function () {
    $e = Employe::factory()->create(['salaire_base' => 90_000, 'chantier_id' => $this->a->id]);
    pointer($e, $this->a, range(2, 11));
    $this->paie->generer($this->periode);

    $page = Livewire::actingAs(utilisateur(Role::Rh))->test(Periode::class, ['periode' => $this->periode])
        ->call('ouvrirBulletin', bulletinDe($e)->id)->assertSet('imputation.0.jours', 10.0)
        ->call('ajouterImputation')->set('imputation.1.chantier_id', $this->a->id)->set('imputation.1.jours', 5)
        ->call('changerImputation')->assertHasErrors()                                   // chantier en double
        ->set('imputation.1.chantier_id', $this->b->id)->call('changerImputation')->assertHasNoErrors()
        ->call('generer');
    expect(bulletinDe($e)->ventilation()->pluck('montant', 'nom')->all())->toEqual(['Chantier A' => 60_000.0, 'Chantier B' => 30_000.0]);

    $page->call('revenirAuPointage')->assertSet('imputation', [['chantier_id' => $this->a->id, 'jours' => 10.0]]);
    expect(bulletinDe($e)->ventilation())->toHaveCount(1);
    $rh = utilisateur(Role::Rh);
    $this->actingAs($rh)->get(route('pdf.journal-paie', $this->periode))->assertOk();
    $this->actingAs($rh)->get(route('pdf.bulletin', bulletinDe($e)))->assertOk();
});

it('ne déplace pas un ancien pointage quand l\'employé a changé de chantier', function () {
    $e = Employe::factory()->create(['chantier_id' => $this->a->id]);
    pointer($e, $this->a, [10]);
    $e->update(['chantier_id' => $this->b->id]); // muté depuis
    $rh = utilisateur(Role::Rh);

    Livewire::actingAs($rh)->test(PagePointage::class)->set('date', '2026-11-10')
        ->set('chantier', (string) $this->b->id)->assertCount('lignes', 0)
        ->set('chantier', (string) $this->a->id)->assertCount('lignes', 1)->call('toutPresent', false)->call('enregistrer')->assertHasNoErrors();
    expect($e->pointages()->sole()->chantier_id)->toBe($this->a->id)->and($e->pointages()->sole()->present)->toBeFalse();

    $chef = utilisateur(Role::ChefChantier);
    Chantier::query()->update(['chef_chantier_id' => $chef->id]);
    $corps = ['date' => '2026-11-10', 'pointages' => [['employe_id' => $e->id, 'present' => true]]];
    $this->actingAs($chef, 'sanctum')->postJson("/api/chantiers/{$this->b->id}/pointage", $corps)->assertUnprocessable();
    $this->postJson("/api/chantiers/{$this->a->id}/pointage", $corps)->assertOk();
    $this->postJson("/api/chantiers/{$this->b->id}/pointage", ['date' => '2026-12-01'] + $corps)->assertOk(); // nouveau chantier, jour non pointé
});

// ───────────── Contrat commencé ou terminé dans le mois ─────────────

it('proratise la fin de contrat, l\'embauche, et ne compte pas les absences hors contrat', function () {
    $fin = Employe::factory()->create(['salaire_base' => 300_000, 'date_embauche' => '2025-01-01', 'date_fin_contrat' => '2026-11-05']);
    pointer($fin, null, [4, 9, 10], false); // seule l'absence du 4 est sous contrat
    $sorti = Employe::factory()->create(['salaire_base' => 300_000, 'date_embauche' => '2025-01-01', 'date_fin_contrat' => '2026-11-15', 'statut' => 'sorti']);
    $entre = Employe::factory()->create(['salaire_base' => 300_000, 'date_embauche' => '2026-11-21']);
    $complet = Employe::factory()->create(['salaire_base' => 300_000, 'date_fin_contrat' => '2026-11-30']);
    $ancien = Employe::factory()->create(['date_embauche' => '2025-01-01', 'date_fin_contrat' => '2026-10-31']);

    $this->paie->generer($this->periode);
    expect((float) bulletinDe($fin)->salaire_du)->toEqual(40_000.0)      // 5 jours − 1 absence
        ->and((float) bulletinDe($sorti)->salaire_du)->toEqual(150_000.0)
        ->and((float) bulletinDe($entre)->salaire_du)->toEqual(100_000.0)
        ->and((float) bulletinDe($complet)->salaire_du)->toEqual(300_000.0)
        ->and(bulletinDe($ancien))->toBeNull();
});

it('ne paie rien pour un mois entièrement absent, même en février', function () {
    $e = Employe::factory()->create(['salaire_base' => 280_000, 'date_embauche' => '2024-01-01']);
    Conge::create(['employe_id' => $e->id, 'type' => 'absence_injustifiee', 'date_debut' => '2026-02-01', 'date_fin' => '2026-02-28', 'statut' => 'approuve']);
    $this->paie->generer($this->paie->ouvrirPeriode('2026-02'));
    expect((float) bulletinDe($e)->salaire_du)->toEqual(0.0);
});

it('retire au recalcul le bulletin d\'un employé qui n\'est plus concerné et libère son avance', function () {
    $e = Employe::factory()->create(['date_embauche' => '2025-01-01']);
    $avance = Avance::create(['employe_id' => $e->id, 'date_avance' => '2026-11-03', 'montant' => 5_000, 'periode_retenue' => '2026-11']);
    $this->paie->generer($this->periode);
    expect($avance->fresh()->bulletin_id)->not->toBeNull();

    $e->update(['date_fin_contrat' => '2026-10-20', 'statut' => 'sorti']);
    $this->paie->generer($this->periode);
    expect(bulletinDe($e))->toBeNull()->and($avance->fresh()->bulletin_id)->toBeNull();
});

it('signale les contrats terminés et les jours pointés après la fin', function () {
    Employe::factory()->create(['nom' => 'Oubli', 'date_fin_contrat' => '2026-11-10']);
    $apres = Employe::factory()->create(['nom' => 'Encore', 'date_fin_contrat' => '2026-11-10']);
    pointer($apres, $this->a, [12, 13]);
    $this->paie->generer($this->periode);

    Livewire::actingAs(utilisateur(Role::Rh))->test(Periode::class, ['periode' => $this->periode])
        ->assertSee('contrat terminé le 10/11/2026')->assertSee('2 jour(s) pointé(s) après la fin de contrat');
    expect(collect(app(TableauDeBordService::class)->pour(utilisateur(Role::Rh))['alertes'])->pluck('texte')->join(' '))->toContain('2 employé(s) actif(s) dont le contrat est terminé');
});

// ───────────── Clôture étanche ─────────────

it('refuse de clôturer des bulletins périmés', function () {
    $e = Employe::factory()->create(['salaire_base' => 300_000]);
    $this->paie->generer($this->periode);
    pointer($e, $this->a, [9], false);
    $u = utilisateur(Role::Comptable);

    expect(fn () => $this->paie->cloturer($this->periode->fresh(), $u))->toThrow(ValidationException::class, 'Recalculer');
    expect((float) bulletinDe($e)->salaire_du)->toEqual(300_000.0)->and($this->periode->fresh()->estCloturee())->toBeFalse();
    $this->paie->generer($this->periode);
    $this->paie->cloturer($this->periode, $u);
    expect($this->periode->fresh()->estCloturee())->toBeTrue();
});

it('verrouille le pointage du mois clôturé sur tous les canaux', function () {
    $chef = utilisateur(Role::ChefChantier);
    $this->a->update(['chef_chantier_id' => $chef->id]);
    $e = Employe::factory()->create(['chantier_id' => $this->a->id]);
    pointer($e, $this->a, [10]);
    $this->paie->generer($this->periode);
    $this->paie->cloturer($this->periode, utilisateur(Role::Comptable));

    $page = Livewire::actingAs($chef)->test(PagePointage::class)->set('chantier', (string) $this->a->id)->set('date', '2026-11-10')->assertSee('Paie clôturée')
        ->call('toutPresent', false)->call('enregistrer')->assertHasErrors('date');
    $page->set('date', '2026-12-01')->call('enregistrer')->assertHasNoErrors(); // mois suivant ouvert

    $corps = ['date' => '2026-11-10', 'pointages' => [['employe_id' => $e->id, 'present' => false]]];
    $this->actingAs($chef)->postJson('/hors-ligne/sync', ['uuid' => (string) Str::uuid(), 'type' => 'pointage', 'payload' => json_encode($corps + ['chantier_id' => $this->a->id])])
        ->assertUnprocessable()->assertJsonValidationErrors('date');
    $this->actingAs($chef, 'sanctum')->postJson("/api/chantiers/{$this->a->id}/pointage", $corps)->assertUnprocessable();
    expect($e->pointages()->whereDate('date_pointage', '2026-11-10')->sole()->present)->toBeTrue();
    expect(fn () => $e->pointages()->whereDate('date_pointage', '2026-11-10')->sole()->delete())->toThrow(ValidationException::class);
});

it('verrouille les congés approuvés du mois clôturé, pas les simples demandes', function () {
    $e = Employe::factory()->create();
    $conge = fn ($statut, $du, $au) => Conge::create(['employe_id' => $e->id, 'type' => 'maladie', 'date_debut' => $du, 'date_fin' => $au, 'statut' => $statut]);
    $approuve = $conge('approuve', '2026-11-03', '2026-11-04');
    $this->paie->generer($this->periode);
    $this->paie->cloturer($this->periode, utilisateur(Role::Comptable));

    $demande = $conge('demande', '2026-11-28', '2026-12-03');
    $page = Livewire::actingAs(utilisateur(Role::Rh))->test(Conges::class)->call('traiter', $demande->id, 'approuve')->call('supprimer', $approuve->id);
    expect($demande->fresh()->statut->value)->toBe('demande')->and($approuve->fresh())->not->toBeNull();
    $page->call('traiter', $demande->id, 'refuse');
    expect($demande->fresh()->statut->value)->toBe('refuse')->and($conge('approuve', '2026-12-01', '2026-12-02')->exists)->toBeTrue();
});

it('n\'enregistre les salaires qu\'une fois en cas de double clôture', function () {
    Employe::factory()->create(['chantier_id' => $this->a->id]);
    $this->paie->generer($this->periode);
    [$x, $y] = [$this->periode->fresh(), $this->periode->fresh()]; // deux onglets ouverts avant la clôture
    $u = utilisateur(Role::Comptable);
    $this->paie->cloturer($x, $u);
    expect(fn () => $this->paie->cloturer($y, $u))->toThrow(ValidationException::class)
        ->and(fn () => $this->paie->ajouterLigne(bulletinDe(Employe::first()), TypeLignePaie::Prime, 'Tard', 1000))->toThrow(ValidationException::class);
    $d = Depense::where('source_type', PeriodePaie::class)->sole();
    expect(fn () => DB::transaction(fn () => $d->replicate()->save()))->toThrow(UniqueConstraintViolationException::class);

    // Après réouverture, la clôture suivante recrée bien la dépense.
    $this->paie->rouvrir($x->fresh());
    $this->paie->cloturer($y->fresh(), $u);
    expect(Depense::where('source_type', PeriodePaie::class)->count())->toBe(1);
});

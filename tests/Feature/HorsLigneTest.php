<?php

use App\Enums\Role;
use App\Models\Article;
use App\Models\CategorieDepense;
use App\Models\Chantier;
use App\Models\Depense;
use App\Models\Employe;
use App\Models\Pointage;
use App\Models\RapportJournalier;
use App\Models\SyncOperation;
use App\Services\StockService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function envoi(string $type, array $payload, array $extra = []): array
{
    return ['uuid' => (string) Str::uuid(), 'type' => $type, 'payload' => json_encode($payload), 'saisi_le' => now()->toIso8601String(), ...$extra];
}

it('sert le manifeste, le service worker versionné et la page hors-ligne', function () {
    $this->get('/manifest.webmanifest')->assertOk()->assertJsonPath('display', 'standalone')->assertJsonPath('start_url', '/?source=pwa');
    $sw = $this->get('/sw.js')->assertOk()->assertHeader('Service-Worker-Allowed', '/');
    expect($sw->getContent())->not->toContain('__VERSION__')->toContain("addEventListener('sync'");
    $this->get('/pwa/offline-core.js')->assertOk();
    expect(file_exists(public_path('offline.html')))->toBeTrue();
});

it('exige une session pour les références et la synchronisation', function () {
    $this->getJson('/hors-ligne/references')->assertUnauthorized();
    $this->postJson('/hors-ligne/sync', envoi('avancement', []))->assertUnauthorized();
});

it('fournit au chef ses seuls chantiers, avec tâches et employés', function () {
    $chef = utilisateur(Role::ChefChantier);
    $sien = Chantier::factory()->create(['chef_chantier_id' => $chef->id]);
    Chantier::factory()->create();
    Employe::factory()->create(['chantier_id' => $sien->id]);

    $this->actingAs($chef)->getJson('/hors-ligne/references')->assertOk()
        ->assertJsonCount(1, 'chantiers')
        ->assertJsonPath('chantiers.0.id', $sien->id)
        ->assertJsonCount(1, 'chantiers.0.employes')
        ->assertJsonPath('utilisateur.suivi', [$sien->id])
        ->assertJsonStructure(['csrf', 'categories', 'modes_paiement', 'types_lignes', 'articles']);
    $this->actingAs($chef)->get('/terrain')->assertOk()->assertSee('Saisie hors-ligne');
});

it("n'enregistre jamais deux fois la même saisie (renvoi après coupure)", function () {
    Storage::fake('local');
    $chef = utilisateur(Role::ChefChantier);
    $chantier = Chantier::factory()->create(['chef_chantier_id' => $chef->id]);
    $donnees = envoi('depense', [
        'portee' => 'chantier', 'chantier_id' => $chantier->id,
        'categorie_id' => CategorieDepense::where('portee', 'chantier')->where('systeme', false)->value('id'),
        'date_depense' => now()->subDays(2)->toDateString(), 'libelle' => 'Gasoil', 'montant' => 45000, 'mode_paiement' => 'especes',
    ], ['justificatif' => UploadedFile::fake()->image('recu.jpg')]);

    $this->actingAs($chef)->post('/hors-ligne/sync', $donnees, ['Accept' => 'application/json'])->assertCreated();
    $this->actingAs($chef)->post('/hors-ligne/sync', $donnees, ['Accept' => 'application/json'])->assertOk()->assertJsonPath('deja_traite', true);

    expect(Depense::count())->toBe(1)->and(Depense::first()->justificatif)->not->toBeNull()
        ->and(SyncOperation::count())->toBe(1);
});

it('renvoie les erreurs de validation sans rien enregistrer', function () {
    $chef = utilisateur(Role::ChefChantier);
    $chantier = Chantier::factory()->create(['chef_chantier_id' => $chef->id]);
    $op = envoi('depense', ['portee' => 'chantier', 'chantier_id' => $chantier->id, 'libelle' => '', 'montant' => 0]);

    $this->actingAs($chef)->postJson('/hors-ligne/sync', $op)->assertUnprocessable()->assertJsonValidationErrors(['libelle', 'montant', 'categorie_id']);
    expect(SyncOperation::count())->toBe(0);
});

it('refuse une saisie sur le chantier d\'un autre chef', function () {
    $chef = utilisateur(Role::ChefChantier);
    $autre = Chantier::factory()->create();
    $tache = $autre->taches()->create(['libelle' => 'A', 'date_debut_prevue' => now(), 'date_fin_prevue' => now()->addWeek(), 'cout_prevu' => 1000]);

    $this->actingAs($chef)->postJson('/hors-ligne/sync', envoi('avancement', ['chantier_id' => $autre->id, 'tache_id' => $tache->id, 'avancement' => 50]))->assertForbidden();
    expect($tache->fresh()->avancement)->toBe(0);
});

it('signale un conflit de journal puis remplace sur demande', function () {
    $chef = utilisateur(Role::ChefChantier);
    $chantier = Chantier::factory()->create(['chef_chantier_id' => $chef->id]);
    RapportJournalier::create(['chantier_id' => $chantier->id, 'date_rapport' => now()->toDateString(), 'redige_par' => $chef->id, 'observations' => 'en ligne']);
    $payload = ['chantier_id' => $chantier->id, 'date_rapport' => now()->toDateString(), 'observations' => 'hors ligne', 'lignes' => [['type' => 'travaux', 'designation' => 'Fouilles']]];

    $op = envoi('journal', $payload);
    $this->actingAs($chef)->postJson('/hors-ligne/sync', $op)->assertStatus(409)->assertJsonPath('conflit', 'journal_existant');
    $op['payload'] = json_encode([...$payload, 'remplacer' => true]);
    $this->actingAs($chef)->postJson('/hors-ligne/sync', $op)->assertCreated();

    expect(RapportJournalier::count())->toBe(1)->and(RapportJournalier::first()->observations)->toBe('hors ligne');
});

it('enregistre pointage, sortie de stock et avancement sans le faire reculer', function () {
    $chef = utilisateur(Role::ChefChantier);
    $chantier = Chantier::factory()->create(['chef_chantier_id' => $chef->id]);
    $employe = Employe::factory()->create(['chantier_id' => $chantier->id]);
    $tache = $chantier->taches()->create(['libelle' => 'Béton', 'date_debut_prevue' => now(), 'date_fin_prevue' => now()->addWeek(), 'cout_prevu' => 1000, 'avancement' => 60]);
    $article = Article::create(['code' => 'C1', 'designation' => 'Ciment', 'unite' => 'sac']);
    app(StockService::class)->entree($article, 100, 5000, ['date_mouvement' => now()->subWeek()->toDateString()]);

    $this->actingAs($chef)->postJson('/hors-ligne/sync', envoi('pointage', ['chantier_id' => $chantier->id, 'date' => now()->subDay()->toDateString(), 'pointages' => [['employe_id' => $employe->id, 'present' => true, 'heures_sup' => 2]]]))->assertCreated();
    $this->actingAs($chef)->postJson('/hors-ligne/sync', envoi('sortie_stock', ['chantier_id' => $chantier->id, 'article_id' => $article->id, 'quantite' => 10]))->assertCreated();
    $this->actingAs($chef)->postJson('/hors-ligne/sync', envoi('sortie_stock', ['chantier_id' => $chantier->id, 'article_id' => $article->id, 'quantite' => 500]))->assertUnprocessable();
    $this->actingAs($chef)->postJson('/hors-ligne/sync', envoi('avancement', ['chantier_id' => $chantier->id, 'tache_id' => $tache->id, 'avancement' => 40]))->assertCreated();
    expect($tache->fresh()->avancement)->toBe(60);
    $this->actingAs($chef)->postJson('/hors-ligne/sync', envoi('avancement', ['chantier_id' => $chantier->id, 'tache_id' => $tache->id, 'avancement' => 80]))->assertCreated();

    expect(Pointage::where('employe_id', $employe->id)->value('heures_sup'))->toEqual(2)
        ->and((float) $article->fresh()->stock_actuel)->toBe(90.0)
        ->and($tache->fresh()->avancement)->toBe(80);
});

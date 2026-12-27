<?php

use App\Enums\Role;
use App\Enums\StatutDecompte;
use App\Enums\StatutDepense;
use App\Livewire\Admin\Utilisateurs;
use App\Livewire\Depenses\Index as Depenses;
use App\Livewire\Logistique\Stock;
use App\Livewire\Marches\Show as FicheMarche;
use App\Livewire\Parametres\Depenses as Parametres;
use App\Models\Article;
use App\Models\CategorieDepense;
use App\Models\Chantier;
use App\Models\Depense;
use App\Models\Fournisseur;
use App\Models\Marche;
use App\Models\User;
use App\Services\DepenseService;
use App\Services\StockService;
use App\Services\TableauDeBordService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// ───────────── 1. Décomptes payés en plusieurs fois ─────────────

it('garde le reste à encaisser après un paiement partiel', function () {
    $direction = utilisateur(Role::Direction);
    $m = Marche::factory()->create(['montant_ht' => 10_000_000, 'taux_tva' => 19, 'taux_retenue_garantie' => 5, 'statut' => 'en_cours']);
    $reste = fn () => app(TableauDeBordService::class)->pour($direction)['marches']['a_encaisser'];

    $page = Livewire::actingAs($direction)->test(FicheMarche::class, ['marche' => $m])
        ->call('nouveauDecompte')->set('decompte.montant_ht', 10_000_000)
        ->assertSet('decompte.net_a_payer', 11_305_000.0) // 11 900 000 TTC − 5 %
        ->call('enregistrerDecompte')->assertHasNoErrors();
    $d = $m->decomptes()->first();

    $page->call('ouvrirEncaissements', $d->id)->set('encaissement.montant', 1_000_000)->call('encaisser')->assertHasNoErrors();
    expect($d->fresh()->statut)->toBe(StatutDecompte::PartiellementPaye)->and($reste())->toEqual(10_305_000.0);

    $page->set('encaissement.montant', 20_000_000)->call('encaisser')->assertHasErrors('encaissement.montant');
    $page->set('encaissement.montant', 10_305_000)->call('encaisser')->assertHasNoErrors();
    expect($d->fresh()->statut)->toBe(StatutDecompte::Paye)->and($reste())->toEqual(0.0)
        ->and($m->fresh()->montant_encaisse)->toEqual(11_305_000.0);

    // Un décompte encaissé ne se supprime pas ; annuler un paiement rouvre le reste.
    $page->call('supprimerDecompte', $d->id);
    expect($d->fresh())->not->toBeNull();
    $page->call('annulerEncaissement', $d->encaissements()->where('montant', 10_305_000)->first()->id);
    expect($d->fresh()->statut)->toBe(StatutDecompte::PartiellementPaye)->and($reste())->toEqual(10_305_000.0);
});

it('calcule le statut payé à partir des encaissements, sans choix manuel', function () {
    $m = Marche::factory()->create(['montant_ht' => 1_000_000]);
    Livewire::actingAs(utilisateur(Role::Direction))->test(FicheMarche::class, ['marche' => $m])
        ->call('nouveauDecompte')->set('decompte.montant_ht', 1_000_000)->set('decompte.statut', 'paye')
        ->call('enregistrerDecompte')->assertHasErrors('decompte.statut');
});

it('reprend les anciens décomptes payés dans les encaissements', function () {
    $migration = require database_path('migrations/2026_12_27_000200_create_encaissements_table.php');
    $m = Marche::factory()->create(['montant_ht' => 30_000_000, 'taux_tva' => 19, 'taux_retenue_garantie' => 5]);
    $migration->down();
    foreach ([[1, 1_000_000, 'paye', '2026-05-02'], [2, 11_305_000, 'paye', '2026-06-02'], [3, 0, 'soumis', null]] as [$n, $paye, $statut, $date]) {
        DB::table('decomptes')->insert(['marche_id' => $m->id, 'numero' => $n, 'date_decompte' => '2026-04-01', 'montant_ht' => 10_000_000,
            'montant_paye' => $paye, 'statut' => $statut, 'date_paiement' => $date]);
    }
    $migration->up();

    [$partiel, $solde, $soumis] = $m->decomptes()->get()->all();
    expect($partiel->statut)->toBe(StatutDecompte::PartiellementPaye)->and($partiel->reste_a_encaisser)->toEqual(10_305_000.0)
        ->and($partiel->encaissements()->first()->date_encaissement->toDateString())->toBe('2026-05-02')
        ->and($solde->statut)->toBe(StatutDecompte::Paye)->and($solde->reste_a_encaisser)->toEqual(0.0)
        ->and($soumis->statut)->toBe(StatutDecompte::Soumis)->and($soumis->encaissements()->count())->toBe(0);
});

// ───────────── 2. Matériaux comptés une seule fois ─────────────

function achatCiment(array $attributs): Depense
{
    return Depense::factory()->create([
        'libelle' => 'Achat ciment', 'date_depense' => now()->subDays(2)->toDateString(), 'montant' => 500_000, 'statut' => 'validee',
        'categorie_id' => CategorieDepense::where('nom', 'like', '%atériaux%')->where('portee', $attributs['portee'])->first()->id, ...$attributs,
    ]);
}

it('ne compte pas deux fois un achat de chantier passé par le stock', function () {
    $c = Chantier::factory()->create();
    $a = Article::create(['code' => 'CIM', 'designation' => 'Ciment', 'unite' => 'sac']);
    $achat = achatCiment(['portee' => 'chantier', 'chantier_id' => $c->id]);

    $page = Livewire::actingAs(utilisateur(Role::Logistique))->test(Stock::class)->call('nouveauMouvement', 'entree', $a->id)
        ->set('mouvement.quantite', 100)->set('mouvement.prix_unitaire', 5000)
        ->call('enregistrerMouvement')->assertHasErrors('mouvement.achat') // l'achat doit être précisé
        ->set('mouvement.achat', 'existant')->assertSee('Achat ciment')
        ->set('mouvement.depense_id', $achat->id)->call('enregistrerMouvement')->assertHasNoErrors();
    expect($c->coutTotal())->toEqual(0.0); // encore en stock

    app(StockService::class)->sortie($a, 100, $c->id, ['date_mouvement' => now()->subDay()->toDateString()]);
    expect($c->coutTotal())->toEqual(500_000.0);

    $direction = utilisateur(Role::Direction);
    $this->actingAs($direction)->get(route('chantiers.show', ['chantier' => $c, 'onglet' => 'finances']))->assertOk()->assertSee('Achats passés par le stock');
    $this->actingAs($direction)->get(route('pdf.chantier', $c))->assertOk();
    $ligne = Livewire::actingAs($direction)->test(\App\Livewire\Rapports\Index::class)->viewData('chantiers')->firstWhere('model.id', $c->id);
    expect($ligne['depenses'] + $ligne['materiaux'])->toEqual(500_000.0);
});

it('crée la dépense d\'achat depuis l\'entrée en stock, à faire valider', function () {
    $u = utilisateur(Role::Logistique);
    $a = Article::create(['code' => 'FER', 'designation' => 'Fer 12', 'unite' => 'barre']);
    $f = Fournisseur::create(['nom' => 'Quincaillerie']);
    app(StockService::class)->receptionner($a, 10, 7500, ['date_mouvement' => now()->toDateString(), 'fournisseur_id' => $f->id, 'saisi_par' => $u->id], $u, 'nouveau');

    $d = Depense::firstOrFail();
    expect((float) $d->montant)->toEqual(75_000.0)->and($d->statut)->toBe(StatutDepense::EnAttente)
        ->and($d->portee->value)->toBe('interne')->and($d->fournisseur_id)->toBe($f->id)
        ->and($a->mouvements()->first()->depense_id)->toBe($d->id);
});

it('rattache après coup une ancienne entrée à son achat', function () {
    $c = Chantier::factory()->create();
    $a = Article::create(['code' => 'CIM', 'designation' => 'Ciment', 'unite' => 'sac']);
    $achat = achatCiment(['portee' => 'chantier', 'chantier_id' => $c->id]);
    $stock = app(StockService::class);
    $entree = $stock->entree($a, 100, 5000, ['date_mouvement' => now()]);
    $stock->sortie($a, 100, $c->id, ['date_mouvement' => now()]);
    expect($c->coutTotal())->toEqual(1_000_000.0);

    Livewire::actingAs(utilisateur(Role::Logistique))->test(Stock::class)->assertSee('Rattacher à un achat')
        ->call('ouvrirRattachement', $entree->id)->set('rattachement.depense_id', $achat->id)->call('rattacher')->assertHasNoErrors();
    expect($c->coutTotal())->toEqual(500_000.0);
});

// ───────────── 3. Contrôle des dépenses ─────────────

it('applique le plafond du comptable et le justificatif obligatoire', function () {
    $service = app(DepenseService::class);
    $comptable = utilisateur(Role::Comptable);
    $direction = utilisateur(Role::Direction);
    $auteur = utilisateur(Role::ChefChantier);
    $grosse = Depense::factory()->create(['montant' => 50_000_000, 'statut' => 'en_attente', 'saisi_par' => $auteur->id, 'justificatif' => null]);

    expect(DepenseService::blocageValidation($grosse, $comptable))->toContain('plafond')
        ->and(DepenseService::blocageValidation($grosse, $direction))->toContain('Justificatif');
    expect(fn () => $service->valider($grosse, $direction))->toThrow(ValidationException::class);

    $grosse->update(['justificatif' => 'justificatifs/f.pdf']);
    $service->valider($grosse, $direction);
    expect($grosse->fresh()->statut)->toBe(StatutDepense::Validee);
});

it('empêche de modifier une dépense puis de la valider soi-même', function () {
    $comptable = utilisateur(Role::Comptable);
    $d = Depense::factory()->create(['montant' => 20_000, 'statut' => 'en_attente', 'saisi_par' => utilisateur(Role::ChefChantier)->id]);

    $page = Livewire::actingAs($comptable)->test(Depenses::class);
    $page->call('modifier', $d->id)->call('enregistrer')->assertHasNoErrors();
    expect($d->fresh()->modifie_par)->toBeNull(); // rien n'a changé
    $page->call('modifier', $d->id)->set('form.montant', 90_000)->call('enregistrer')->assertHasNoErrors();
    $page->call('valider', $d->id)->call('validerSelection');
    expect($d->fresh()->statut)->toBe(StatutDepense::EnAttente);

    Livewire::actingAs(utilisateur(Role::Direction))->test(Depenses::class)->call('validerSelection');
    expect($d->fresh()->statut)->toBe(StatutDepense::Validee);
});

// ───────────── 4. Droits retirés = accès coupé ─────────────

it('bloque les actions d\'un administrateur rétrogradé dont la page est restée ouverte', function () {
    $admin = utilisateur(Role::Admin);
    $page = Livewire::actingAs($admin)->test(Utilisateurs::class);
    $admin->update(['role' => Role::ChefChantier]);
    auth()->setUser($admin->fresh());

    $page->call('editer')->assertForbidden();
    expect(User::count())->toBe(1);
});

it('bloque aussi les catégories et fournisseurs après retrait du droit', function () {
    $u = utilisateur(Role::Comptable);
    $page = Livewire::actingAs($u)->test(Parametres::class);
    $u->update(['role' => Role::Logistique]);
    auth()->setUser($u->fresh());

    $page->call('editerCategorie')->assertForbidden();
});

it('coupe la session et le jeton d\'un compte désactivé', function () {
    $u = utilisateur(Role::Admin);
    $jeton = $u->createToken('tel')->plainTextToken;
    $this->withToken($jeton)->getJson('/api/me')->assertOk();
    $u->update(['actif' => false]);
    $this->app['auth']->forgetGuards();

    $this->withToken($jeton)->getJson('/api/me')->assertUnauthorized();
    expect($u->tokens()->count())->toBe(0);

    $this->app['auth']->forgetGuards();
    $this->actingAs($u->fresh(), 'web')->get('/')->assertRedirect(route('login'));
    $this->assertGuest('web');
    $this->actingAs($u->fresh(), 'web')->getJson('/hors-ligne/csrf')->assertUnauthorized();
});

// ───────────── 5. Aucun mot de passe par défaut ─────────────

it('refuse de créer l\'administrateur avec un mot de passe absent, court ou déjà publié', function (?string $mdp) {
    config(['btp.admin.password' => $mdp]);
    expect(fn () => app(AdminSeeder::class)->run())->toThrow(RuntimeException::class);
    expect(User::count())->toBe(0);
})->with([null, '', 'court', 'password', 'ChangezMoi2026!']);

it('crée l\'administrateur avec un vrai mot de passe et ne touche pas à un compte existant', function () {
    config(['btp.admin' => ['email' => 'chef@ex.ne', 'password' => 'Un-vrai-secret-42']]);
    app(AdminSeeder::class)->run();
    config(['btp.admin.password' => null]);
    app(AdminSeeder::class)->run();
    expect(User::sole()->hasRole(Role::Admin))->toBeTrue()
        ->and(file_get_contents(base_path('.env.example')))->toContain("ADMIN_PASSWORD=\n");
});

it('interdit les comptes de démonstration en production', function () {
    $this->app['env'] = 'production';
    expect(fn () => app(DemoSeeder::class)->run())->toThrow(RuntimeException::class);
    expect(User::count())->toBe(0);
});

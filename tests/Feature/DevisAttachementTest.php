<?php

use App\Enums\Role;
use App\Enums\StatutAttachement;
use App\Livewire\Chantiers\Attachement as PageAttachement;
use App\Livewire\Chantiers\ImportDevis as PageImport;
use App\Livewire\Chantiers\Show;
use App\Models\Chantier;
use App\Models\DevisLigne;
use App\Services\Devis\AttachementService;
use App\Services\Devis\ImportDevis;
use App\Services\Devis\LecteurDevis;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Classeur de test reprenant les particularités des devis réels (DQE de puits). */
function devisExcel(array $feuilles): string
{
    $classeur = new Spreadsheet;
    $classeur->removeSheetByIndex(0);
    foreach ($feuilles as $nom => $lignes) {
        $f = $classeur->createSheet();
        $f->setTitle($nom);
        $f->fromArray($lignes, null, 'A1', true);
    }
    $chemin = tempnam(sys_get_temp_dir(), 'dqe').'.xlsx';
    (new Xlsx($classeur))->save($chemin);

    return $chemin;
}

function dqePuits(): array
{
    return [
        ['Cadre Devis quantitatif et estimatif'],
        ['LOT 6 : Construction de deux puits cimentés dans la localité de Illatunfa'],
        ['Nº', 'Désignation', 'Unité', 'Qtté Prevue', 'PU en FCFA', 'Montant total en FCFA', 'Qtté Réalisé', 'Prix total'],
        [0, 'GENERALITES'],
        ['0.1', 'Panneau de chantier', 'U', 2, 200000, '=D5*E5', 2, '=G5*E5'],
        [null, 'SOUS TOTAL 0', null, null, null, '=F5'],
        [2, 'FONÇAGE A SEC'],
        ['2.1', 'Fonçage à sec Ø 2,10 m'],
        [null, '- De 0 à 20 m.', 'ml', 40, 90000, '=D9*E9', 40, '=G9*E9'],
        [null, '- Au delà de 20 m.', 'ml', 20, 110000, '=D10*E10', 5, '=G10*E10'],
        ['2.2', 'Fonçage sous la nappe', 'ml', 10, 200000, '=D11*E11'],
        [null, 'Ce prix rémunère le fonçage y compris toutes sujétions.'],
        [null, 'SOUS TOTAL 2', null, null, null, '=SUM(F9:F11)'],
        ['3.5 .6', 'Dispositif de ventouse', 'U', 1, 50000, '=D14*E14'],
        [6, 'ANALYSE PHYSICO-CHIMIQUE', null, 2, 100000, '=D15*E15'],
        ['8.1', 'Équipe de mise en eau', 'Jour', 'PM'],
        [null, 'TOTAL GENARAL HT', null, null, null, 1000],
        [null, 'TVA 19%', null, null, null, 190],
    ];
}

it('lit un devis : chapitres, sous-lignes, descriptions, PM, numéros abîmés, quantités réalisées', function () {
    $blocs = app(LecteurDevis::class)->lire(devisExcel(['Feuil1' => dqePuits(), 'bordereaux' => [['Nº', 'Désignation', 'Unité', 'PU en FCFA', 'PU en lettre'], ['0.1', 'Panneau', 'U', 200000, 'deux cent mille']]]));

    expect($blocs)->toHaveCount(1); // le bordereau (sans quantités) est ignoré
    $b = $blocs[0];
    expect($b['titre'])->toContain('LOT 6')
        ->and($b['nb_postes'])->toBe(7)
        ->and($b['total_calcule'])->toEqual(400000 + 3600000 + 2200000 + 2000000 + 50000 + 200000)
        ->and($b['total_fichier'])->toEqual(1000.0)
        ->and($b['a_quantites_realisees'])->toBeTrue()
        ->and($b['avertissements'])->not->toBeEmpty(); // total du fichier ≠ total recalculé

    $par = collect($b['lignes'])->keyBy('designation');
    expect($par['- De 0 à 20 m.']['type'])->toBe('poste')
        ->and($b['lignes'][$par['- De 0 à 20 m.']['parent']]['numero'])->toBe('2.1')
        ->and($par['Fonçage sous la nappe']['description'])->toContain('Ce prix rémunère')
        ->and($par['Dispositif de ventouse']['numero'])->toBe('3.5.6')
        ->and($par['Équipe de mise en eau']['pm'])->toBeTrue()
        ->and($par['Équipe de mise en eau']['quantite'])->toBeNull()
        ->and($par['ANALYSE PHYSICO-CHIMIQUE']['parent'])->toBeNull() // poste « 6 » remonté au niveau 1
        ->and($par['- Au delà de 20 m.']['quantite_realisee'])->toEqual(5.0)
        ->and($par->has('SOUS TOTAL 2'))->toBeFalse();
});

it('lit un en-tête sur deux lignes et plusieurs devis dans une même feuille', function () {
    $lignes = [
        ['Réf.', 'Désignation des ouvrages', 'Unité', 'Quatité', 'PRIX'],
        [null, null, null, null, 'Unitaire', 'Total'],
        ['I', 'TERRASSEMENT'],
        ['I.1', 'Fouilles', 'm3', 10, 5000, 50000],
        ['MONTANT TOTAL BORNE FONTAINE', null, null, null, null, 50000],
        [],
        ['LOT 2 : Travaux dans la localité de Absik'],
        ['N°', 'Désignation des travaux', 'Unité', 'Qté', 'PU en chiffres (FCFA)', 'PU en lettres', 'Montant (FCFA)'],
        ['I — INSTALLATION DU CHANTIER'],
        ['I', 'Installation du chantier', 'FF', 1, 2000000, 'deux millions', 2000000],
        ['TOTAL GÉNÉRAL HT', null, null, null, null, null, 2000000],
    ];
    $blocs = app(LecteurDevis::class)->lire(devisExcel(['Ouvrages' => $lignes]));

    expect($blocs)->toHaveCount(2)
        ->and($blocs[0]['total_calcule'])->toEqual(50000.0)
        ->and($blocs[0]['total_fichier'])->toEqual(50000.0)
        ->and($blocs[1]['titre'])->toContain('Absik')
        ->and($blocs[1]['total_calcule'])->toEqual(2000000.0)
        ->and($blocs[1]['avertissements'])->toBeEmpty();
    $l = $blocs[1]['lignes'];
    expect($l[0]['type'])->toBe('titre')->and($l[0]['designation'])->toBe('INSTALLATION DU CHANTIER')
        ->and($l[1]['parent'])->toBe(0); // le poste « I » reste sous le titre « I — … »
});

function chantierAvecDevis(array $attributs = []): Chantier
{
    $c = Chantier::factory()->create($attributs);
    $bloc = app(LecteurDevis::class)->lire(devisExcel(['Feuil1' => dqePuits()]))[0];
    app(ImportDevis::class)->importer($c, [['bloc' => $bloc]], utilisateur(Role::Direction), 'devis.xlsx', creerAttachement: true);

    return $c->fresh();
}

it('importe le devis et crée l\'attachement n°1 en brouillon à partir des quantités réalisées', function () {
    $c = chantierAvecDevis();

    expect($c->devis->postes()->count())->toBe(7)
        ->and($c->devis->totalHt())->toEqual(8450000.0)
        ->and($c->devis->lignes()->where('type', DevisLigne::TITRE)->count())->toBeGreaterThan(0);
    $att = $c->attachements()->first();
    expect($att->statut)->toBe(StatutAttachement::Brouillon)
        ->and($c->devis->calculer($att->quantites())->totalRealise)->toEqual(400000 + 3600000 + 550000.0);
});

it('importe plusieurs ouvrages avec un nombre d\'exemplaires', function () {
    $c = Chantier::factory()->create();
    $bloc = ['titre' => 'Borne fontaine', 'feuille' => 'BF', 'total_fichier' => null, 'lignes' => [
        ['type' => 'poste', 'niveau' => 1, 'parent' => null, 'numero' => '1', 'designation' => 'Fouilles', 'description' => null, 'unite' => 'm3', 'quantite' => 10.0, 'pm' => false, 'prix_unitaire' => 1000.0, 'quantite_realisee' => null],
    ]];
    $devis = app(ImportDevis::class)->importer($c, [['bloc' => $bloc, 'coefficient' => 2], ['bloc' => $bloc, 'coefficient' => 1]], utilisateur(Role::Direction));

    expect($devis->totalHt())->toEqual(30000.0)
        ->and($devis->lignes->where('type', 'titre')->pluck('designation')->all())->toBe(['Borne fontaine (× 2)', 'Borne fontaine']);
});

it('calcule l\'avancement pondéré par les montants et le montant de la période', function () {
    $c = chantierAvecDevis();
    $direction = utilisateur(Role::Direction);
    $service = app(AttachementService::class);
    $postes = $c->devis->postes()->get()->keyBy('designation');

    $att1 = $c->attachements()->first();
    $service->valider($att1, $direction);
    expect((float) $att1->fresh()->montant_cumule)->toEqual(4550000.0)
        ->and((float) $att1->fresh()->avancement)->toEqual(round(4550000 / 8450000 * 100, 2))
        ->and($c->fresh()->avancement)->toEqual(round(round(4550000 / 8450000 * 100, 2), 1));

    // Attachement n°2 : pré-rempli avec le n°1, on ajoute 15 ml au-delà de 20 m.
    $att2 = $service->nouveau($c->fresh(), $direction);
    expect($att2->numero)->toBe(2)->and($att2->quantites())->toHaveCount(3);
    $service->enregistrer($att2, [$postes['- Au delà de 20 m.']->id => '20'], ['date_attachement' => now()->toDateString()]);
    $service->valider($att2->fresh(), $direction);

    expect((float) $att2->fresh()->montant_periode)->toEqual(15 * 110000.0)
        ->and((float) $att2->fresh()->montant_cumule)->toEqual(4550000 + 1650000.0);
    expect(fn () => $service->enregistrer($att2->fresh(), [], []))->toThrow(ValidationException::class);
    expect(fn () => $service->annulerValidation($att1->fresh()))->toThrow(ValidationException::class);

    $service->annulerValidation($att2->fresh());
    expect($c->fresh()->avancement)->toEqual(round(round(4550000 / 8450000 * 100, 2), 1));
});

it('saisit un attachement en quantités ou en pourcentage, et seule la direction le valide', function () {
    $chef = utilisateur(Role::ChefChantier);
    $c = chantierAvecDevis(['chef_chantier_id' => $chef->id]);
    $att = $c->attachements()->first();
    $panneau = $c->devis->postes()->where('designation', 'Panneau de chantier')->first();
    $nappe = $c->devis->postes()->where('designation', 'Fonçage sous la nappe')->first();

    Livewire::actingAs($chef)->test(PageAttachement::class, ['chantier' => $c, 'attachement' => $att])
        ->call('fixerPourcentage', $nappe->id, '50')
        ->assertSet("quantites.{$nappe->id}", '5')
        ->set("quantites.{$panneau->id}", '1,5')
        ->set('controleur', 'Bureau de contrôle X')
        ->call('enregistrer')->assertHasNoErrors()
        ->call('valider')->assertForbidden();

    expect($att->fresh()->quantites()[$panneau->id])->toEqual(1.5)
        ->and($att->fresh()->controleur)->toBe('Bureau de contrôle X');

    Livewire::actingAs(utilisateur(Role::Direction))->test(PageAttachement::class, ['chantier' => $c, 'attachement' => $att])
        ->call('valider')->assertHasNoErrors();
    expect($att->fresh()->estValide())->toBeTrue();
});

it('refuse la saisie d\'attachement sur le chantier d\'un autre chef', function () {
    $c = chantierAvecDevis(['chef_chantier_id' => utilisateur(Role::ChefChantier)->id]);

    Livewire::actingAs(utilisateur(Role::ChefChantier))
        ->test(PageAttachement::class, ['chantier' => $c, 'attachement' => $c->attachements()->first()])
        ->assertForbidden();
});

it('importe un devis depuis l\'écran d\'import et affiche l\'onglet devis', function () {
    $direction = utilisateur(Role::Direction);
    $c = Chantier::factory()->create();
    $fichier = UploadedFile::fake()->createWithContent('devis.xlsx', file_get_contents(devisExcel(['Feuil1' => dqePuits()])));

    $page = Livewire::actingAs($direction)->test(PageImport::class, ['chantier' => $c])
        ->set('fichier', $fichier)->assertHasNoErrors()
        ->assertSee('LOT 6');
    $cle = array_key_first($page->get('choix'));
    $page->assertSet("choix.$cle.ok", true)->call('importer')->assertRedirect();

    expect($c->fresh()->devis->postes()->count())->toBe(7);
    Livewire::actingAs($direction)->test(Show::class, ['chantier' => $c->fresh()])
        ->set('onglet', 'devis')->assertSee('Panneau de chantier')->assertSee('Attachements (1)');

    $this->actingAs($direction)->get(route('pdf.attachement', [$c, $c->attachements()->first()]))->assertOk();
});

it('réserve l\'import du devis à la direction', function () {
    $c = Chantier::factory()->create();
    Livewire::actingAs(utilisateur(Role::ChefChantier))->test(PageImport::class, ['chantier' => $c])->assertForbidden();
});

it('bloque la modification du devis après validation d\'un attachement', function () {
    $c = chantierAvecDevis();
    $direction = utilisateur(Role::Direction);
    app(AttachementService::class)->valider($c->attachements()->first(), $direction);
    $ligne = $c->devis->postes()->first();

    Livewire::actingAs($direction)->test(Show::class, ['chantier' => $c])->call('modifierLigne', $ligne->id)->assertSet('modalLigne', false);
    expect(fn () => app(ImportDevis::class)->importer($c, [['bloc' => ['lignes' => []]]], $direction))->toThrow(ValidationException::class);
});

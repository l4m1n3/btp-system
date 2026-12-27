<?php

use App\Enums\Role;
use App\Livewire\Chantiers\Attachement as PageAttachement;
use App\Livewire\Chantiers\Show;
use App\Models\Attachement;
use App\Models\Chantier;
use App\Services\Devis\AttachementService;
use App\Services\Devis\ExportAttachement;
use App\Services\Devis\ImportDevis;
use App\Services\Devis\LecteurDevis;
use App\Support\MontantEnLettres;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Attachement à deux sites, sur le modèle du lot 6 « puits pastoraux ». */
function feuilleMultiSites(): array
{
    return [
        ['ATTACHEMENT N° 01 — LOT 6 : Construction de deux puits cimentés pastoraux'],
        ['Entreprise : Test'],
        ['Marché  : N° 0355'],
        ["Date de l'attachement : 30/11/2025"],
        [],
        ['N°', 'Désignation', 'Unité', 'Qté marché', 'PU (FCFA)', 'Montant marché (FCFA)', 'Qté exécutée Illatunfa', 'Qté exécutée Irrigan', 'Qté cumulée exécutée', 'Montant exécuté (FCFA)', "Taux d'exéc. (%)"],
        ['1', 'MOBILISATION'],
        ['1.1', 'Amené du matériel', 'Fft', 1, 2000000, '=D8*E8', 1, 1, 1, '=I8*N(E8)'],   // forfait commun : cumul forcé à 1
        ['SOUS TOTAL 1', null, null, null, null, '=SUM(F8:F8)'],
        ['2', 'FONÇAGE'],
        ['2.1', 'Fonçage de 0 à 20 m', 'ml', 40, 90000, '=D11*E11', 20, 15.5, '=SUM(G11:H11)', '=I11*N(E11)'],
        ['2.2', 'Formation', 'U', 6, 350000, '=D12*E12', 0, 0, '=SUM(G12:H12)', '=I12*N(E12)', null, 'Où sont les rapports ?'],
        ['SOUS TOTAL 2', null, null, null, null, '=SUM(F11:F12)'],
        ['8', 'OPERATIONS PARTICULIERES'],
        ['8.1', 'Mise en eau', 'Jour', 'PM', null, 0, null, null, '=SUM(G15:H15)', '=I15*N(E15)'],
        ['TOTAL GENERAL HT', null, null, null, null, '=F9+F13'],
    ];
}

function chantierMultiSites(array $attributs = []): Chantier
{
    $c = Chantier::factory()->create($attributs);
    $bloc = app(LecteurDevis::class)->lire(devisExcel(['Attachement' => feuilleMultiSites()]))[0];
    app(ImportDevis::class)->importer($c, [['bloc' => $bloc]], utilisateur(Role::Direction), 'att.xlsx', creerAttachement: true);

    return $c->fresh();
}

function exporterAttachement(Attachement $att): string
{
    $chemin = tempnam(sys_get_temp_dir(), 'att').'.xlsx';
    (new Xlsx(app(ExportAttachement::class)->generer($att->chantier->fresh(), $att)))->save($chemin);

    return $chemin;
}

it('écrit les montants en toutes lettres', function (int $n, string $texte) {
    expect(MontantEnLettres::fcfa($n))->toBe($texte);
})->with([
    [0, 'Zéro Franc CFA'],
    [1, 'Un Franc CFA'],
    [71, 'Soixante et onze Francs CFA'],
    [80, 'Quatre-vingts Francs CFA'],
    [81, 'Quatre-vingt-un Francs CFA'],
    [91, 'Quatre-vingt-onze Francs CFA'],
    [200, 'Deux cents Francs CFA'],
    [1000, 'Mille Francs CFA'],
    [80200, 'Quatre-vingt mille deux cents Francs CFA'],
    [1000000, 'Un million de Francs CFA'],
    [80000000, 'Quatre-vingts millions de Francs CFA'],
    [30702000, 'Trente millions sept cent deux mille Francs CFA'],
    [30999500, 'Trente millions neuf cent quatre-vingt-dix-neuf mille cinq cents Francs CFA'],
]);

it('importe un attachement multi-sites : sites, cumul du fichier, remarques et date', function () {
    $c = chantierMultiSites();
    $att = $c->attachements()->first();
    $sites = $c->devis->sites->pluck('nom', 'id');
    $postes = $c->devis->postes()->get()->keyBy('numero');
    $d = $att->details();

    expect($sites->values()->all())->toBe(['Illatunfa', 'Irrigan'])
        ->and($c->devis->intitule)->toStartWith('LOT 6')
        ->and($att->date_attachement->toDateString())->toBe('2025-11-30')
        ->and($d[$postes['1.1']->id]['cumul'])->toEqual(1.0)
        ->and(array_values($d[$postes['1.1']->id]['sites']))->toEqual([1.0, 1.0])
        ->and($d[$postes['2.1']->id]['cumul'])->toEqual(35.5)
        ->and($d[$postes['2.2']->id]['observation'])->toBe('Où sont les rapports ?');
});

it('ne prend pas les colonnes précédent / période pour des sites', function () {
    $bloc = app(LecteurDevis::class)->lire(devisExcel(['F' => [
        ['N°', 'Désignation', 'Unité', 'Qté', 'PU', 'Montant', 'Qté réalisée précédente', 'Qté réalisée période', 'Qté réalisée cumulée'],
        ['1.1', 'Fouilles', 'm3', 10, 1000, 10000, 2, 3, 5],
    ]]))[0];

    expect($bloc['sites'])->toBe([])->and($bloc['lignes'][0]['quantite_realisee'])->toEqual(5.0);
});

it('calcule le cumul comme somme des sites, corrigeable puis rétabli', function () {
    $direction = utilisateur(Role::Direction);
    $c = chantierMultiSites();
    $att = $c->attachements()->first();
    [$s1, $s2] = $c->devis->sites->pluck('id')->all();
    $postes = $c->devis->postes()->get()->keyBy('numero');
    [$p, $f] = [$postes['2.1']->id, $postes['1.1']->id];

    $page = Livewire::actingAs($direction)->test(PageAttachement::class, ['chantier' => $c, 'attachement' => $att])
        ->assertSee('Illatunfa')->assertSee('Francs CFA TTC')
        ->assertSet("quantites.$f", '1')
        ->set("quantitesSites.$p.$s2", '20')->assertSet("quantites.$p", '40')
        ->set("quantites.$p", '39')->assertSee('cumul différent de la somme des sites')
        ->set("quantites.$p", '')->assertSet("quantites.$p", '40')
        ->set("quantitesSites.$p.$s1", 'abc')->call('enregistrer')->assertHasErrors("quantitesSites.$p.$s1")
        ->set("quantitesSites.$p.$s1", '12,5')
        ->set("remarques.$p", 'Vu sur place')
        ->call('enregistrer')->assertHasNoErrors();

    $d = $att->fresh()->details();
    expect($d[$p])->toEqual(['cumul' => 32.5, 'sites' => [$s1 => 12.5, $s2 => 20.0], 'observation' => 'Vu sur place'])
        ->and($d[$f]['cumul'])->toEqual(1.0); // la correction du forfait est conservée

    $page->call('valider')->assertHasNoErrors()->assertSee('Vu sur place');
    expect((float) $att->fresh()->montant_cumule)->toEqual(2000000 + 32.5 * 90000);

    // L'attachement suivant reprend les quantités par site, pas les remarques.
    $suivant = app(AttachementService::class)->nouveau($c->fresh(), $direction);
    expect($suivant->details()[$p])->toEqual(['cumul' => 32.5, 'sites' => [$s1 => 12.5, $s2 => 20.0], 'observation' => null]);
    $this->actingAs($direction)->get(route('pdf.attachement', [$c, $suivant]))->assertOk();
    $this->actingAs($direction)->get(route('export.attachement', [$c, $suivant]))->assertOk();
});

it('exporte un classeur aux formules actives, relu à l\'identique par l\'import', function () {
    $c = chantierMultiSites();
    $att = $c->attachements()->first();
    $chemin = exporterAttachement($att);
    $f = \PhpOffice\PhpSpreadsheet\IOFactory::load($chemin)->getActiveSheet();

    expect($f->getCell('F8')->getValue())->toBe('=D8*N(E8)')
        ->and($f->getCell('I8')->getValue())->toEqual(1)                 // cumul corrigé : valeur
        ->and($f->getCell('I11')->getValue())->toBe('=SUM(G11:H11)')    // cumul normal : formule
        ->and($f->getCell('A13')->getValue())->toBe('SOUS TOTAL 2')
        ->and($f->getCell('J13')->getValue())->toBe('=SUM(J11:J12)')
        ->and($f->getCell('J17')->getCalculatedValue())->toEqual(5195000)
        ->and($f->getCell('J18')->getCalculatedValue())->toEqual(987050)
        ->and($f->getCell('J19')->getCalculatedValue())->toEqual(6182050)
        ->and($f->getCell('A21')->getCalculatedValue())->toContain('Six millions cent quatre-vingt-deux mille cinquante Francs CFA TTC');

    $f->setCellValue('G11', 19);
    \PhpOffice\PhpSpreadsheet\Calculation\Calculation::getInstance($f->getParent())->clearCalculationCache();
    expect($f->getCell('A21')->getCalculatedValue())->toContain('à mettre à jour');

    $bloc = app(LecteurDevis::class)->lire($chemin)[0];
    expect($bloc['sites'])->toBe(['Illatunfa', 'Irrigan'])
        ->and($bloc['total_calcule'])->toEqual($c->devis->totalHt())
        ->and($bloc['total_fichier'])->toEqual($c->devis->totalHt())
        ->and(collect($bloc['lignes'])->firstWhere('numero', '2.2')['observation'])->toBe('Où sont les rapports ?');
});

it('gère les sites depuis l\'onglet devis', function () {
    $direction = utilisateur(Role::Direction);
    $c = chantierMultiSites();
    $s1 = $c->devis->sites->first()->id;

    $page = Livewire::actingAs($direction)->test(Show::class, ['chantier' => $c])->set('onglet', 'devis')
        ->set('nouveauSite', 'Irrigan')->call('ajouterSite')->assertHasErrors('nouveauSite')
        ->set('nouveauSite', 'Tamaya')->call('ajouterSite')->assertHasNoErrors()->assertSee('Tamaya');
    expect($c->devis->sites()->count())->toBe(3);

    $page->call('supprimerSite', $s1); // des quantités sont saisies : refusé
    $page->call('supprimerSite', $c->devis->sites()->firstWhere('nom', 'Tamaya')->id);
    expect($c->devis->sites()->pluck('nom')->all())->toBe(['Illatunfa', 'Irrigan']);

    app(AttachementService::class)->valider($c->attachements()->first(), $direction);
    $page->set('nouveauSite', 'Autre')->call('ajouterSite');
    expect($c->devis->sites()->count())->toBe(2);

    Livewire::actingAs(utilisateur(Role::Comptable))->test(Show::class, ['chantier' => $c])->call('ajouterSite')->assertForbidden();
});

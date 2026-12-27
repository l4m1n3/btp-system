<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\HorsLigneController;
use App\Http\Controllers\PwaController;
use App\Livewire;
use Illuminate\Support\Facades\Route;

// Application installable (PWA) : accessibles sans connexion.
Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');
Route::get('/sw.js', [PwaController::class, 'serviceWorker'])->name('pwa.sw');
Route::get('/pwa/offline-core.js', [PwaController::class, 'script'])->name('pwa.script');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('login.submit');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/', Livewire\Dashboard::class)->name('dashboard');
    Route::get('/profil', Livewire\Profil::class)->name('profil');

    // Marchés et clients
    Route::get('/marches', Livewire\Marches\Index::class)->name('marches.index');
    Route::get('/marches/{marche}', Livewire\Marches\Show::class)->name('marches.show');
    Route::get('/marches/{marche}/avenants/{avenant}', Livewire\Marches\Avenant::class)->name('marches.avenant');
    Route::get('/clients', Livewire\Clients\Index::class)->name('clients.index');

    // Chantiers
    Route::get('/chantiers', Livewire\Chantiers\Index::class)->name('chantiers.index');
    Route::get('/chantiers/{chantier}', Livewire\Chantiers\Show::class)->name('chantiers.show');
    Route::get('/chantiers/{chantier}/journal/{rapport?}', Livewire\Chantiers\Journal::class)->name('chantiers.journal');
    Route::get('/chantiers/{chantier}/devis/import', Livewire\Chantiers\ImportDevis::class)->name('chantiers.devis.import');
    Route::get('/chantiers/{chantier}/attachements/{attachement?}', Livewire\Chantiers\Attachement::class)->name('chantiers.attachement');

    // Dépenses
    Route::get('/depenses', Livewire\Depenses\Index::class)->name('depenses.index');
    Route::get('/depenses/{depense}/justificatif', [DocumentController::class, 'justificatif'])->name('depenses.justificatif');
    Route::get('/parametres/depenses', Livewire\Parametres\Depenses::class)->name('parametres.depenses');

    // Logistique
    Route::get('/materiels', Livewire\Logistique\Materiels::class)->name('materiels.index');
    Route::get('/stock', Livewire\Logistique\Stock::class)->name('stock.index');

    // RH et paie
    Route::get('/employes', Livewire\Rh\Employes::class)->name('employes.index');
    Route::get('/employes/{employe}', Livewire\Rh\EmployeShow::class)->name('employes.show');
    Route::get('/pointage', Livewire\Rh\Pointage::class)->name('pointage.index');
    Route::get('/conges', Livewire\Rh\Conges::class)->name('conges.index');
    Route::get('/avances', Livewire\Rh\Avances::class)->name('avances.index');
    Route::get('/paie', Livewire\Paie\Index::class)->name('paie.index');
    Route::get('/paie/{periode}', Livewire\Paie\Periode::class)->name('paie.show');

    // Rapports, documents et exports
    Route::get('/rapports', Livewire\Rapports\Index::class)->name('rapports.index');
    Route::prefix('documents')->group(function () {
        Route::get('/bulletins/{bulletin}', [DocumentController::class, 'bulletin'])->name('pdf.bulletin');
        Route::get('/paie/{periode}/journal', [DocumentController::class, 'journalPaie'])->name('pdf.journal-paie');
        Route::get('/chantiers/{chantier}/situation', [DocumentController::class, 'chantier'])->name('pdf.chantier');
        Route::get('/chantiers/{chantier}/attachements/{attachement}', [DocumentController::class, 'attachement'])->name('pdf.attachement');
        Route::get('/chantiers/{chantier}/attachements/{attachement}/excel', [DocumentController::class, 'exportAttachement'])->name('export.attachement');
        Route::get('/chantiers/{chantier}/modele-devis.xlsx', [DocumentController::class, 'modeleDevis'])->name('chantiers.devis.modele');
        Route::get('/depenses.pdf', [DocumentController::class, 'depenses'])->name('pdf.depenses');
        Route::get('/depenses.xlsx', [DocumentController::class, 'exportDepenses'])->name('export.depenses');
    });

    // Saisie terrain hors-ligne et synchronisation
    Route::get('/terrain', [HorsLigneController::class, 'terrain'])->name('terrain');
    Route::prefix('hors-ligne')->name('hors-ligne.')->group(function () {
        Route::get('/references', [HorsLigneController::class, 'references'])->name('references');
        Route::get('/csrf', [HorsLigneController::class, 'csrf'])->name('csrf');
        Route::post('/sync', [HorsLigneController::class, 'sync'])->middleware('throttle:300,1')->name('sync');
    });

    // Administration
    Route::get('/utilisateurs', Livewire\Admin\Utilisateurs::class)->name('utilisateurs.index');
});

<?php

namespace App\Http\Controllers;

use App\Exports\DepensesExport;
use App\Models\Attachement;
use App\Models\Bulletin;
use App\Models\Chantier;
use App\Models\Depense;
use App\Models\PeriodePaie;
use App\Services\Devis\ExportAttachement;
use App\Services\Devis\ModeleDevis;
use App\Support\FiltreDepenses;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * Documents générés : PDF (bulletins, journal de paie, situation de chantier, état des dépenses),
 * export Excel et justificatifs de dépenses (stockage privé).
 */
class DocumentController extends Controller
{
    public function bulletin(Bulletin $bulletin)
    {
        $this->authorize('paie.view');
        $bulletin->load(['employe', 'periode', 'lignes', 'avances', 'chantier', 'imputations.chantier']);

        return Pdf::loadView('pdf.bulletin', ['b' => $bulletin])
            ->stream('bulletin-'.$bulletin->periode->mois.'-'.Str::slug($bulletin->employe->nom_complet).'.pdf');
    }

    public function journalPaie(PeriodePaie $periode)
    {
        $this->authorize('paie.view');
        $bulletins = $periode->bulletins()->with(['employe', 'chantier', 'imputations.chantier'])->get()->sortBy(fn ($b) => $b->employe->nom);

        return Pdf::loadView('pdf.journal-paie', compact('periode', 'bulletins'))->setPaper('a4', 'landscape')
            ->stream('journal-paie-'.$periode->mois.'.pdf');
    }

    public function chantier(Chantier $chantier)
    {
        $this->authorize('chantier.voir', $chantier);
        $chantier->load(['marche.client', 'chef', 'taches']);
        $depenses = $chantier->depenses()->validees()->with('categorie')->orderBy('date_depense')->get();
        $materiaux = $chantier->mouvementsStock()->with('article')->where('type', 'sortie')->orderBy('date_mouvement')->get();

        return Pdf::loadView('pdf.chantier', compact('chantier', 'depenses', 'materiaux'))
            ->stream('situation-'.Str::slug($chantier->code).'-'.now()->format('Y-m-d').'.pdf');
    }

    public function attachement(Chantier $chantier, Attachement $attachement)
    {
        $this->authorize('chantier.voir', $chantier);
        abort_unless($attachement->chantier_id === $chantier->id, 404);
        $chantier->load(['marche.client', 'devis.lignes', 'devis.sites']);
        abort_unless($chantier->devis, 404);
        $chantier->devis->appliquerAvenants($attachement->avenantsPrisEnCompte());
        $precedent = $attachement->precedent();
        $calcul = $chantier->devis->calculer($attachement->quantites(), $precedent?->quantites() ?? []);
        $details = $attachement->details();

        return Pdf::loadView('pdf.attachement', compact('chantier', 'attachement', 'precedent', 'calcul', 'details'))
            ->setPaper('a4', 'landscape')
            ->stream('attachement-'.$attachement->numero.'-'.Str::slug($chantier->code).'.pdf');
    }

    /** Attachement au format Excel, formules actives. */
    public function exportAttachement(Chantier $chantier, Attachement $attachement, ExportAttachement $export)
    {
        $this->authorize('chantier.voir', $chantier);
        abort_unless($attachement->chantier_id === $chantier->id, 404);
        $chantier->load(['marche.client', 'devis.lignes', 'devis.sites']);
        abort_unless($chantier->devis, 404);
        $classeur = $export->generer($chantier, $attachement);

        return response()->streamDownload(function () use ($classeur) {
            (new XlsxWriter($classeur))->save('php://output');
            $classeur->disconnectWorksheets();
        }, 'attachement-'.$attachement->numero.'-'.Str::slug($chantier->code).'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function depenses(Request $request)
    {
        $this->authorize('rapports.view');
        $depenses = FiltreDepenses::requete($request, $request->user())->get();

        return Pdf::loadView('pdf.depenses', ['depenses' => $depenses, 'filtre' => FiltreDepenses::description($request)])
            ->setPaper('a4', 'landscape')->stream('etat-depenses-'.now()->format('Y-m-d').'.pdf');
    }

    public function exportDepenses(Request $request)
    {
        $this->authorize('rapports.view');

        return Excel::download(new DepensesExport(FiltreDepenses::requete($request, $request->user())), 'depenses-'.now()->format('Y-m-d').'.xlsx');
    }

    public function justificatif(Depense $depense)
    {
        abort_unless($depense->justificatif && Depense::visiblePour(request()->user())->whereKey($depense->id)->exists(), 404);
        abort_unless(Gate::any(['depenses.view', 'depenses.create']), 403);

        return Storage::disk('local')->response($depense->justificatif);
    }

    /** Modèle Excel de devis (DQE) à remplir, puis à importer sur le chantier. */
    public function modeleDevis(Chantier $chantier, ModeleDevis $modele)
    {
        $this->authorize('chantier.voir', $chantier);
        $this->authorize('devis.manage');
        $classeur = $modele->generer($chantier);

        return response()->streamDownload(function () use ($classeur) {
            (new XlsxWriter($classeur))->save('php://output');
            $classeur->disconnectWorksheets();
        }, 'modele-devis-'.Str::slug($chantier->code).'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}

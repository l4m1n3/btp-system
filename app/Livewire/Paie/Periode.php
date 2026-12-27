<?php

namespace App\Livewire\Paie;

use App\Enums\TypeLignePaie;
use App\Livewire\Concerns\Notifie;
use App\Models\Bulletin;
use App\Models\PeriodePaie;
use App\Services\PaieService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Periode extends Component
{
    use Notifie;

    public PeriodePaie $periode;

    public bool $modal = false;

    public ?int $bulletinId = null;

    public array $ligne = [];

    public array $imputation = [];

    public function mount(PeriodePaie $periode): void
    {
        $this->authorize('paie.view');
        $this->periode = $periode;
    }

    /** mount() ne s'exécute qu'à l'ouverture : le droit est revérifié à chaque action. */
    public function hydrate(): void
    {
        $this->authorize('paie.view');
    }

    public function generer(PaieService $paie): void
    {
        $this->authorize('paie.manage');
        $this->executer(fn () => $this->succes($paie->generer($this->periode).' bulletin(s) calculé(s) à partir du pointage, des absences et des avances.'));
    }

    public function ouvrirBulletin(int $id): void
    {
        $this->bulletinId = $id;
        $b = $this->bulletin();
        $this->ligne = ['type' => TypeLignePaie::Prime->value, 'libelle' => '', 'montant' => ''];
        $this->chargerImputation($b);
        $this->resetValidation();
        $this->modal = true;
    }

    public function ajouterLigne(PaieService $paie): void
    {
        $this->authorize('paie.manage');
        $this->validate([
            'ligne.type' => ['required', Rule::enum(TypeLignePaie::class)],
            'ligne.libelle' => 'required|string|max:100',
            'ligne.montant' => 'required|numeric|min:1',
        ], [], ['ligne.libelle' => 'libellé', 'ligne.montant' => 'montant']);
        $this->executer(function () use ($paie) {
            $paie->ajouterLigne($this->bulletin(), TypeLignePaie::from($this->ligne['type']), $this->ligne['libelle'], (float) $this->ligne['montant']);
            $this->ligne['libelle'] = '';
            $this->ligne['montant'] = '';
        });
    }

    public function supprimerLigne(int $ligneId, PaieService $paie): void
    {
        $this->authorize('paie.manage');
        $this->executer(fn () => $paie->supprimerLigne($this->bulletin(), $ligneId));
    }

    public function changerImputation(PaieService $paie): void
    {
        $this->authorize('paie.manage');
        $this->validate([
            'imputation' => 'required|array|min:1',
            'imputation.*.chantier_id' => 'nullable|distinct|exists:chantiers,id',
            'imputation.*.jours' => 'required|numeric|gt:0|max:31',
        ], ['imputation.*.chantier_id.distinct' => 'Chaque chantier ne doit apparaître qu\'une fois.'], ['imputation.*.jours' => 'jours', 'imputation.*.chantier_id' => 'chantier']);
        if (collect($this->imputation)->filter(fn ($l) => ! $l['chantier_id'])->count() > 1) {
            $this->addError('imputation', 'Le siège ne doit apparaître qu\'une fois.');

            return;
        }
        $this->executer(function () use ($paie) {
            $paie->imputer($this->bulletin(), array_map(fn ($l) => ['chantier_id' => (int) $l['chantier_id'] ?: null, 'jours' => (float) $l['jours']], array_values($this->imputation)));
            $this->succes('Répartition enregistrée ; elle sera conservée aux recalculs.');
        });
    }

    public function ajouterImputation(): void
    {
        $this->imputation[] = ['chantier_id' => '', 'jours' => ''];
    }

    public function retirerImputation(int $i): void
    {
        unset($this->imputation[$i]);
        $this->imputation = array_values($this->imputation);
    }

    public function revenirAuPointage(PaieService $paie): void
    {
        $this->authorize('paie.manage');
        $this->executer(function () use ($paie) {
            $paie->revenirAuPointage($this->bulletin());
            $this->chargerImputation($this->bulletin());
            $this->succes('Répartition recalculée selon le pointage.');
        });
    }

    private function chargerImputation(Bulletin $b): void
    {
        $this->imputation = $b->ventilation()->map(fn ($v) => ['chantier_id' => $v['chantier_id'] ?? '', 'jours' => $v['jours'] ?? 1])->all();
    }

    public function basculerPaye(int $id): void
    {
        $this->authorize('paie.manage');
        $this->bulletinId = $id;
        $b = $this->bulletin();
        $b->update(['paye' => ! $b->paye, 'date_paiement' => $b->paye ? null : now()]);
    }

    public function cloturer(PaieService $paie): void
    {
        $this->authorize('paie.cloturer');
        $this->executer(function () use ($paie) {
            $paie->cloturer($this->periode, auth()->user());
            $this->periode->refresh();
            $this->succes('Paie clôturée : la masse salariale a été enregistrée dans les dépenses.');
        });
    }

    public function rouvrir(PaieService $paie): void
    {
        abort_unless(auth()->user()->hasRole('admin'), 403);
        $paie->rouvrir($this->periode);
        $this->periode->refresh();
        $this->succes('Période rouverte ; les dépenses de salaires générées ont été supprimées.');
    }

    private function bulletin(): Bulletin
    {
        return $this->periode->bulletins()->with(['employe', 'lignes', 'avances', 'chantier', 'imputations.chantier'])->findOrFail($this->bulletinId);
    }

    private function executer(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->erreur($e->validator->errors()->first());
        }
    }

    public function render()
    {
        $bulletins = $this->periode->bulletins()->with(['employe', 'chantier', 'imputations.chantier'])->get()->sortBy(fn ($b) => $b->employe->nom);

        return view('livewire.paie.periode', [
            'bulletins' => $bulletins,
            'bulletin' => $this->modal && $this->bulletinId ? $this->bulletin() : null,
            'chantiers' => \App\Models\Chantier::orderBy('nom')->pluck('nom', 'id'),
            'parImputation' => $bulletins->flatMap(fn ($b) => $b->ventilation())->groupBy('nom')->map(fn ($g) => $g->sum('montant')),
            'avertissements' => $this->periode->estCloturee() ? [] : app(PaieService::class)->avertissements($this->periode),
        ])->title('Paie '.$this->periode->libelle);
    }
}

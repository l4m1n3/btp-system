<?php

namespace App\Livewire\Chantiers;

use App\Livewire\Concerns\Notifie;
use App\Models\Chantier;
use App\Services\Devis\ImportDevis as ServiceImport;
use App\Services\Devis\LecteurDevis;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/** Import du devis (DQE) d'un chantier depuis un fichier Excel, avec aperçu et contrôle des totaux. */
class ImportDevis extends Component
{
    use Notifie, WithFileUploads;

    public Chantier $chantier;

    public $fichier = null;

    public ?string $cle = null;

    public ?string $nomFichier = null;

    /** @var array<string,array{ok: bool, coef: int|string}> clé du bloc => choix */
    public array $choix = [];

    public ?string $apercu = null;

    public bool $creerAttachement = true;

    public function mount(Chantier $chantier): void
    {
        $this->authorize('chantier.voir', $chantier);
        $this->authorize('devis.manage');
        $this->chantier = $chantier;
    }

    /** mount() ne s'exécute qu'à l'ouverture : le droit est revérifié à chaque action. */
    public function hydrate(): void
    {
        $this->authorize('chantier.voir', $this->chantier);
        $this->authorize('devis.manage');
    }

    public function updatedFichier(): void
    {
        $this->validate(['fichier' => 'required|file|max:10240'], [], ['fichier' => 'fichier']);
        $ext = strtolower($this->fichier->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'xlsm', 'xls'], true)) {
            $this->addError('fichier', 'Choisissez un fichier Excel (.xlsx ou .xls).');
            $this->fichier = null;

            return;
        }

        try {
            $blocs = app(LecteurDevis::class)->lire($this->fichier->getRealPath());
        } catch (\Throwable $e) {
            report($e);
            $this->addError('fichier', 'Impossible de lire ce fichier Excel.');

            return;
        }

        $this->nomFichier = $this->fichier->getClientOriginalName();
        $this->cle = 'import-devis:'.Str::uuid();
        Cache::put($this->cle, $blocs, now()->addHours(3));
        $this->choix = [];
        foreach ($blocs as $b) {
            $this->choix[$b['cle']] = ['ok' => count($blocs) === 1, 'coef' => 1];
        }
        $this->apercu = $blocs[0]['cle'] ?? null;
        $this->fichier = null;
        unset($this->blocs);

        if ($blocs === []) {
            $this->addError('fichier', 'Aucun devis reconnu : il faut une ligne d\'en-tête avec au moins « Désignation » et « Quantité ».');
        }
    }

    /** @return list<array<string,mixed>> */
    #[Computed]
    public function blocs(): array
    {
        return $this->cle ? (Cache::get($this->cle) ?? []) : [];
    }

    public function voir(string $cle): void
    {
        $this->apercu = $cle;
    }

    public function importer(ServiceImport $service)
    {
        $this->authorize('devis.manage');
        if ($this->cle && Cache::get($this->cle) === null) {
            $this->addError('selection', 'L\'analyse du fichier a expiré : déposez-le à nouveau.');

            return null;
        }
        $this->validate(['choix.*.coef' => 'required|integer|min:1|max:1000'], [], ['choix.*.coef' => 'nombre d\'ouvrages']);

        $selection = [];
        foreach ($this->blocs as $b) {
            if ($this->choix[$b['cle']]['ok'] ?? false) {
                $selection[] = ['bloc' => $b, 'coefficient' => (int) $this->choix[$b['cle']]['coef']];
            }
        }
        $devis = $service->importer($this->chantier, $selection, auth()->user(), $this->nomFichier, $this->creerAttachement);
        Cache::forget($this->cle);

        session()->flash('success', 'Devis importé : '.$devis->postes()->count().' postes, '.fcfa($devis->totalHt()).' HT.');

        return $this->redirectRoute('chantiers.show', ['chantier' => $this->chantier, 'onglet' => 'devis'], navigate: true);
    }

    public function render()
    {
        $blocs = collect($this->blocs);
        $selection = $blocs->filter(fn ($b) => $this->choix[$b['cle']]['ok'] ?? false);

        return view('livewire.chantiers.import-devis', [
            'blocsListe' => $blocs,
            'blocApercu' => $blocs->firstWhere('cle', $this->apercu),
            'totalSelection' => $selection->sum(fn ($b) => $b['total_calcule'] * max(1, (int) ($this->choix[$b['cle']]['coef'] ?? 1))),
            'selectionRealisee' => $selection->contains(fn ($b) => $b['a_quantites_realisees']),
            'devisExistant' => $this->chantier->devis()->exists(),
            'verrouille' => $this->chantier->attachements()->exists(),
        ])->title('Importer un devis — '.$this->chantier->nom);
    }
}

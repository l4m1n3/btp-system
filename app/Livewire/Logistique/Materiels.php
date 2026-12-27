<?php

namespace App\Livewire\Logistique;

use App\Enums\EtatMateriel;
use App\Enums\TypeMateriel;
use App\Livewire\Concerns\Notifie;
use App\Models\Chantier;
use App\Models\Materiel;
use App\Services\MaterielService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Title('Matériel & engins')]
class Materiels extends Component
{
    use Notifie, WithPagination;

    #[Url]
    public string $recherche = '';

    #[Url]
    public string $etat = '';

    #[Url]
    public string $type = '';

    public bool $modal = false;

    public ?int $editId = null;

    public array $form = [];

    public bool $modalAffectation = false;

    public ?int $materielId = null;

    public array $affectation = [];

    public bool $modalMaintenance = false;

    public array $maintenance = [];

    public bool $modalHistorique = false;

    public function mount(): void
    {
        $this->authorize('logistique.view');
    }

    /** mount() ne s'exécute qu'à l'ouverture : le droit est revérifié à chaque action. */
    public function hydrate(): void
    {
        $this->authorize('logistique.view');
    }

    public function updating($name): void
    {
        if (in_array($name, ['recherche', 'etat', 'type'])) {
            $this->resetPage();
        }
    }

    public function editer(?int $id = null): void
    {
        $this->authorize('logistique.manage');
        $this->resetValidation();
        $m = $id ? Materiel::findOrFail($id) : null;
        $this->editId = $id;
        $this->form = [
            'code' => $m?->code ?? 'MAT-'.str_pad((string) (Materiel::max('id') + 1), 3, '0', STR_PAD_LEFT),
            'designation' => $m?->designation ?? '', 'type' => $m?->type->value ?? TypeMateriel::Engin->value,
            'marque' => $m?->marque ?? '', 'immatriculation' => $m?->immatriculation ?? '',
            'date_acquisition' => $m?->date_acquisition?->toDateString() ?? '', 'valeur_acquisition' => $m?->valeur_acquisition ?? '',
            'notes' => $m?->notes ?? '',
        ];
        $this->modal = true;
    }

    public function enregistrer(): void
    {
        $this->authorize('logistique.manage');
        $data = $this->validate([
            'form.code' => ['required', 'string', 'max:50', Rule::unique('materiels', 'code')->ignore($this->editId)],
            'form.designation' => 'required|string|max:255',
            'form.type' => ['required', Rule::enum(TypeMateriel::class)],
            'form.marque' => 'nullable|string|max:100',
            'form.immatriculation' => 'nullable|string|max:50',
            'form.date_acquisition' => 'nullable|date',
            'form.valeur_acquisition' => 'nullable|numeric|min:0',
            'form.notes' => 'nullable|string',
        ], [], ['form.designation' => 'désignation'])['form'];
        Materiel::updateOrCreate(['id' => $this->editId], array_map(fn ($v) => $v === '' ? null : $v, $data));
        $this->modal = false;
        $this->succes('Matériel enregistré.');
    }

    public function ouvrirAffectation(int $id): void
    {
        $this->authorize('logistique.manage');
        $this->resetValidation();
        $this->materielId = $id;
        $this->affectation = ['chantier_id' => '', 'date_debut' => now()->toDateString()];
        $this->modalAffectation = true;
    }

    public function affecter(MaterielService $service): void
    {
        $this->authorize('logistique.manage');
        $this->validate([
            'affectation.chantier_id' => 'required|exists:chantiers,id',
            'affectation.date_debut' => 'required|date',
        ], [], ['affectation.chantier_id' => 'chantier']);
        try {
            $service->affecter(Materiel::findOrFail($this->materielId), (int) $this->affectation['chantier_id'], $this->affectation['date_debut']);
        } catch (ValidationException $e) {
            $this->addError('affectation.chantier_id', $e->validator->errors()->first());

            return;
        }
        $this->modalAffectation = false;
        $this->succes('Matériel affecté au chantier.');
    }

    public function liberer(Materiel $materiel): void
    {
        $this->authorize('logistique.manage');
        app(MaterielService::class)->liberer($materiel);
        $this->succes('Matériel retourné au parc.');
    }

    public function changerEtat(Materiel $materiel, string $etat): void
    {
        $this->authorize('logistique.manage');
        $etat = app(MaterielService::class)->changerEtat($materiel, EtatMateriel::from($etat));
        $this->succes('État mis à jour : '.$etat->label().'.');
    }

    public function ouvrirMaintenance(int $id): void
    {
        $this->authorize('logistique.manage');
        $this->resetValidation();
        $this->materielId = $id;
        $this->maintenance = ['date_maintenance' => now()->toDateString(), 'type' => 'corrective', 'description' => '', 'cout' => 0, 'etat_apres' => '', 'creer_depense' => true];
        $this->modalMaintenance = true;
    }

    public function enregistrerMaintenance(MaterielService $service): void
    {
        $this->authorize('logistique.manage');
        $regles = collect(MaterielService::reglesMaintenance())->mapWithKeys(fn ($r, $k) => ["maintenance.$k" => $r])->all();
        $data = $this->validate($regles)['maintenance'];
        $service->maintenance(Materiel::findOrFail($this->materielId), $data, auth()->user());
        $this->modalMaintenance = false;
        $this->succes('Maintenance enregistrée.');
    }

    public function voirHistorique(int $id): void
    {
        $this->materielId = $id;
        $this->modalHistorique = true;
    }

    public function render()
    {
        $materiels = Materiel::with('chantier')
            ->when($this->recherche, fn ($q) => $q->where(fn ($q) => $q->whereLike('designation', "%{$this->recherche}%")->orWhereLike('code', "%{$this->recherche}%")->orWhereLike('immatriculation', "%{$this->recherche}%")))
            ->when($this->etat, fn ($q) => $q->where('etat', $this->etat))
            ->when($this->type, fn ($q) => $q->where('type', $this->type))
            ->orderBy('code')->paginate(20);

        return view('livewire.logistique.materiels', [
            'materiels' => $materiels,
            'compteurs' => Materiel::selectRaw('etat, COUNT(*) as nb')->groupBy('etat')->pluck('nb', 'etat'),
            'chantiers' => Chantier::actifs()->orderBy('nom')->pluck('nom', 'id'),
            'historique' => $this->modalHistorique && $this->materielId
                ? Materiel::with(['affectations.chantier', 'maintenances'])->find($this->materielId) : null,
        ]);
    }
}

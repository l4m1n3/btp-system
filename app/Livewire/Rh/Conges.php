<?php

namespace App\Livewire\Rh;

use App\Enums\StatutConge;
use App\Enums\TypeConge;
use App\Livewire\Concerns\Notifie;
use App\Models\Conge;
use App\Models\Employe;
use App\Services\RhService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Title('Congés & absences')]
class Conges extends Component
{
    use Notifie, WithPagination;

    #[Url]
    public string $statut = '';

    #[Url]
    public string $type = '';

    public bool $modal = false;

    public array $form = [];

    public function mount(): void
    {
        $this->authorize('rh.view');
    }

    /** mount() ne s'exécute qu'à l'ouverture : le droit est revérifié à chaque action. */
    public function hydrate(): void
    {
        $this->authorize('rh.view');
    }

    public function creer(): void
    {
        $this->authorize('rh.manage');
        $this->resetValidation();
        $this->form = ['employe_id' => '', 'type' => TypeConge::CongeAnnuel->value, 'date_debut' => now()->toDateString(), 'date_fin' => now()->toDateString(), 'motif' => '', 'approuver' => false];
        $this->modal = true;
    }

    public function enregistrer(RhService $rh): void
    {
        $this->authorize('rh.manage');
        $regles = collect(RhService::reglesConge())->mapWithKeys(fn ($r, $k) => ["form.$k" => is_string($r) ? str_replace('date_debut', 'form.date_debut', $r) : $r])->all();
        $data = $this->validate($regles, [], ['form.employe_id' => 'employé', 'form.date_fin' => 'date de fin'])['form'];

        try {
            $rh->enregistrerConge($data, auth()->user());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $champ => $messages) {
                $this->addError('form.'.$champ, $messages[0]);
            }

            return;
        }
        $this->modal = false;
        $this->succes('Enregistré.');
    }

    public function traiter(Conge $conge, string $decision): void
    {
        $this->authorize('rh.manage');
        abort_unless($conge->statut === StatutConge::Demande, 422);
        try {
            app(RhService::class)->traiterConge($conge, $decision === 'approuve', auth()->user());
        } catch (ValidationException $e) {
            $this->erreur($e->validator->errors()->first());

            return;
        }
        $this->succes($decision === 'approuve' ? 'Congé approuvé.' : 'Congé refusé.');
    }

    public function supprimer(Conge $conge): void
    {
        $this->authorize('rh.manage');
        try {
            $conge->delete();
        } catch (ValidationException $e) {
            $this->erreur($e->validator->errors()->first());

            return;
        }
        $this->succes('Supprimé.');
    }

    public function render()
    {
        return view('livewire.rh.conges', [
            'conges' => Conge::with('employe')
                ->when($this->statut, fn ($q) => $q->where('statut', $this->statut))
                ->when($this->type, fn ($q) => $q->where('type', $this->type))
                ->latest('date_debut')->paginate(20),
            'absentsAujourdhui' => Conge::with('employe')->where('statut', StatutConge::Approuve)
                ->whereDate('date_debut', '<=', today())->whereDate('date_fin', '>=', today())->get(),
            'employes' => Employe::actifs()->orderBy('nom')->get(['id', 'nom', 'prenom', 'matricule']),
        ]);
    }
}

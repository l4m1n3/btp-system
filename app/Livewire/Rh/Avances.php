<?php

namespace App\Livewire\Rh;

use App\Livewire\Concerns\Notifie;
use App\Models\Avance;
use App\Models\Employe;
use App\Services\RhService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Title('Avances sur salaire')]
class Avances extends Component
{
    use Notifie, WithPagination;

    #[Url]
    public string $periode = '';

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
        $this->form = ['employe_id' => '', 'date_avance' => now()->toDateString(), 'montant' => '', 'motif' => '', 'periode_retenue' => now()->format('Y-m')];
        $this->modal = true;
    }

    public function enregistrer(RhService $rh): void
    {
        $this->authorize('rh.manage');
        $regles = collect(RhService::reglesAvance())->mapWithKeys(fn ($r, $k) => ["form.$k" => $r])->all();
        $data = $this->validate($regles, [], ['form.employe_id' => 'employé', 'form.periode_retenue' => 'mois de retenue'])['form'];

        try {
            $rh->enregistrerAvance($data);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $champ => $messages) {
                $this->addError('form.'.$champ, $messages[0]);
            }

            return;
        }
        $this->modal = false;
        $this->succes('Avance enregistrée. Elle sera retenue sur la paie de '.$data['periode_retenue'].'.');
    }

    public function supprimer(Avance $avance): void
    {
        $this->authorize('rh.manage');
        if ($avance->bulletin_id) {
            $this->erreur('Avance déjà retenue sur un bulletin : régénérez la paie après suppression si besoin.');

            return;
        }
        $avance->delete();
        $this->succes('Avance supprimée.');
    }

    public function render()
    {
        return view('livewire.rh.avances', [
            'avances' => Avance::with(['employe', 'bulletin'])
                ->when($this->periode, fn ($q) => $q->where('periode_retenue', $this->periode))
                ->latest('date_avance')->paginate(20),
            'total' => (float) Avance::when($this->periode, fn ($q) => $q->where('periode_retenue', $this->periode))->sum('montant'),
            'employes' => Employe::actifs()->orderBy('nom')->get(['id', 'nom', 'prenom', 'matricule']),
        ]);
    }
}

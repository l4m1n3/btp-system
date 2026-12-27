<?php

namespace App\Livewire\Marches;

use App\Livewire\Concerns\Notifie;
use App\Models\Avenant as AvenantModel;
use App\Models\Devis;
use App\Models\DevisLigne;
use App\Models\Marche;
use App\Services\AvenantService;
use App\Services\Devis\CalculDevis;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/** Avenant à un marché : quantités ajoutées ou retirées aux devis des chantiers, prix nouveaux, délai. */
class Avenant extends Component
{
    use Notifie;

    public Marche $marche;

    public AvenantModel $avenant;

    public string $date_avenant = '';

    public string $objet = '';

    public string $delai_jours = '0';

    public string $montant_ht = '0';

    /** Ligne en cours de saisie. */
    public array $ligne = [];

    public function mount(Marche $marche, AvenantModel $avenant): void
    {
        $this->authorize('marches.view');
        abort_unless($avenant->marche_id === $marche->id, 404);
        $this->marche = $marche;
        $this->avenant = $avenant;
        $this->date_avenant = $avenant->date_avenant->toDateString();
        $this->objet = (string) $avenant->objet;
        $this->delai_jours = (string) $avenant->delai_jours;
        $this->montant_ht = (string) (float) $avenant->montant_ht;
        $this->nouvelleLigne();
    }

    /** mount() ne s'exécute qu'à l'ouverture : le droit est revérifié à chaque action. */
    public function hydrate(): void
    {
        $this->authorize('marches.view');
    }

    private function peutModifier(): bool
    {
        return ! $this->avenant->estSigne() && Gate::allows('marches.manage');
    }

    private function nouvelleLigne(): void
    {
        $this->ligne = [
            'devis_id' => $this->ligne['devis_id'] ?? (string) ($this->devisDuMarche()->first()?->id ?? ''), 'type' => $this->ligne['type'] ?? 'quantite',
            'devis_ligne_id' => '', 'parent_id' => $this->ligne['parent_id'] ?? '', 'numero' => '', 'designation' => '', 'unite' => '', 'quantite' => '', 'prix_unitaire' => '',
        ];
    }

    private function devisDuMarche()
    {
        return Devis::with('chantier')->whereHas('chantier', fn ($q) => $q->where('marche_id', $this->marche->id))->get();
    }

    public function updatedLigneDevisId(): void
    {
        $this->ligne['devis_ligne_id'] = $this->ligne['parent_id'] = '';
    }

    public function enregistrer(): void
    {
        $this->authorize('marches.manage');
        abort_unless($this->peutModifier(), 403);
        $this->sauver();
        $this->succes('Avenant enregistré.');
    }

    private function sauver(): void
    {
        $data = $this->validate([
            'date_avenant' => 'required|date|before_or_equal:today',
            'objet' => 'required|string|max:255',
            'delai_jours' => 'required|integer|between:-3650,3650',
            'montant_ht' => 'required|numeric',
        ], [], ['date_avenant' => 'date', 'delai_jours' => 'délai', 'montant_ht' => 'montant HT']);
        if ($this->avenant->lignes()->exists()) {
            unset($data['montant_ht']); // calculé depuis les lignes
        }
        $this->avenant->update($data);
    }

    public function ajouterLigne(AvenantService $service): void
    {
        $this->authorize('marches.manage');
        abort_unless($this->peutModifier(), 403);
        $nouveau = $this->ligne['type'] === 'nouveau';
        $nombre = fn ($attr, $v, $fail) => CalculDevis::nombre($v) === null ? $fail('Nombre invalide.') : null;
        $this->validate([
            'ligne.devis_id' => 'required|integer', 'ligne.type' => 'required|in:quantite,nouveau',
            'ligne.quantite' => ['required', $nombre],
            'ligne.devis_ligne_id' => $nouveau ? 'nullable' : 'required|integer',
            'ligne.designation' => $nouveau ? 'required|string|max:2000' : 'nullable',
            'ligne.numero' => 'nullable|string|max:30', 'ligne.unite' => 'nullable|string|max:20',
            'ligne.prix_unitaire' => $nouveau ? ['required', $nombre] : 'nullable',
        ], [], ['ligne.devis_ligne_id' => 'poste', 'ligne.quantite' => 'quantité', 'ligne.designation' => 'désignation', 'ligne.prix_unitaire' => 'prix unitaire', 'ligne.devis_id' => 'devis']);

        $quantite = round(CalculDevis::nombre($this->ligne['quantite']), 3);
        try {
            if ($nouveau) {
                $pu = CalculDevis::nombre($this->ligne['prix_unitaire']);
                if ($quantite <= 0 || $pu < 0) {
                    throw ValidationException::withMessages(['ligne.quantite' => 'Un prix nouveau demande une quantité positive.']);
                }
                $service->ajouterPrixNouveau($this->avenant, [
                    'devis_id' => (int) $this->ligne['devis_id'], 'parent_id' => (int) $this->ligne['parent_id'] ?: null, 'numero' => $this->ligne['numero'] ?: null,
                    'designation' => $this->ligne['designation'], 'unite' => $this->ligne['unite'] ?: null, 'quantite' => $quantite, 'prix_unitaire' => $pu,
                ]);
            } else {
                $service->ajouterQuantite($this->avenant, DevisLigne::where('devis_id', $this->ligne['devis_id'])->findOrFail($this->ligne['devis_ligne_id']), $quantite);
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $champ => $messages) {
                $this->addError($champ, $messages[0]);
            }

            return;
        }
        $this->avenant->refresh();
        $this->montant_ht = (string) (float) $this->avenant->montant_ht;
        $this->nouvelleLigne();
    }

    public function supprimerLigne(int $id, AvenantService $service): void
    {
        $this->authorize('marches.manage');
        $this->executer(fn () => $service->supprimerLigne($this->avenant, $id));
        $this->montant_ht = (string) (float) $this->avenant->montant_ht;
    }

    public function signer(AvenantService $service): void
    {
        $this->authorize('marches.manage');
        abort_unless($this->peutModifier(), 403);
        $this->sauver();
        $this->executer(function () use ($service) {
            $service->signer($this->avenant, auth()->user());
            $this->succes("Avenant n°{$this->avenant->numero} signé : il compte dans le marché et les devis.");
        });
    }

    public function annulerSignature(AvenantService $service): void
    {
        $this->authorize('marches.manage');
        $this->executer(function () use ($service) {
            $service->annulerSignature($this->avenant);
            $this->succes('Avenant remis en brouillon.');
        });
    }

    public function supprimer(AvenantService $service)
    {
        $this->authorize('marches.manage');
        abort_unless($this->peutModifier(), 403);
        $service->supprimer($this->avenant);
        session()->flash('success', 'Avenant supprimé.');

        return $this->redirectRoute('marches.show', $this->marche, navigate: true);
    }

    private function executer(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->erreur($e->validator->errors()->first());
        }
        $this->avenant->refresh();
    }

    public function render()
    {
        $modifiable = $this->peutModifier();
        $marche = Marche::with(['avenants', 'decomptes'])->findOrFail($this->marche->id);
        $devis = $modifiable && $this->ligne['devis_id'] ? $this->devisDuMarche()->firstWhere('id', (int) $this->ligne['devis_id'])?->appliquerAvenants() : null;

        return view('livewire.marches.avenant', [
            'm' => $marche,
            'lignes' => $this->avenant->lignes()->with('devis.chantier')->get(),
            'listeDevis' => $this->devisDuMarche(),
            'postes' => $devis?->lignes->filter(fn ($l) => $l->estPoste() && $l->prix_unitaire !== null) ?? collect(),
            'titres' => $devis?->lignes->reject(fn ($l) => $l->estPoste()) ?? collect(),
            'modifiable' => $modifiable,
        ])->title("Avenant n°{$this->avenant->numero} — {$this->marche->reference}");
    }
}

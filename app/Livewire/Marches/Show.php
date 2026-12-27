<?php

namespace App\Livewire\Marches;

use App\Enums\ModePaiement;
use App\Enums\StatutDecompte;
use App\Livewire\Concerns\Notifie;
use App\Models\Attachement;
use App\Models\Decompte;
use App\Models\Marche;
use App\Services\AvenantService;
use App\Services\DecompteService;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Show extends Component
{
    use FormulaireMarche, Notifie;

    public Marche $marche;

    // Décomptes
    public bool $modalDecompte = false;

    public ?int $decompteId = null;

    public array $decompte = [];

    // Encaissements d'un décompte
    public bool $modalEncaissements = false;

    public ?int $encaissementsId = null;

    public array $encaissement = [];

    public function mount(Marche $marche): void
    {
        $this->authorize('marches.view');
        $this->marche = $marche;
    }

    /** mount() ne s'exécute qu'à l'ouverture : le droit est revérifié à chaque action. */
    public function hydrate(): void
    {
        $this->authorize('marches.view');
    }

    public function nouveauDecompte(): void
    {
        $this->authorize('marches.manage');
        $this->resetValidation();
        $this->decompteId = null;
        $this->decompte = [
            'numero' => ($this->marche->decomptes()->max('numero') ?? 0) + 1,
            'date_decompte' => now()->toDateString(), 'attachement_id' => '', 'montant_ht' => '', 'net_a_payer' => '',
            'statut' => StatutDecompte::Soumis->value, 'observations' => '',
        ];
        $this->modalDecompte = true;
    }

    public function modifierDecompte(Decompte $decompte): void
    {
        $this->authorize('marches.manage');
        abort_unless($decompte->marche_id === $this->marche->id, 404);
        $this->resetValidation();
        $this->decompteId = $decompte->id;
        $this->decompte = [
            'numero' => $decompte->numero, 'date_decompte' => $decompte->date_decompte->toDateString(),
            'attachement_id' => $decompte->attachement_id ?? '',
            'montant_ht' => $decompte->montant_ht, 'net_a_payer' => $decompte->net_du,
            'statut' => $decompte->statut->value,
            'observations' => $decompte->observations ?? '',
        ];
        $this->modalDecompte = true;
    }

    public function enregistrerDecompte(DecompteService $service): void
    {
        $this->authorize('marches.manage');
        $data = $this->validate([
            'decompte.numero' => ['required', 'integer', 'min:1', Rule::unique('decomptes', 'numero')->where('marche_id', $this->marche->id)->ignore($this->decompteId)],
            'decompte.date_decompte' => 'required|date',
            'decompte.attachement_id' => 'nullable|integer',
            'decompte.montant_ht' => 'required|numeric|min:0',
            'decompte.net_a_payer' => 'required|numeric|min:0',
            'decompte.statut' => ['required', Rule::enum(StatutDecompte::class)],
            'decompte.observations' => 'nullable|string|max:255',
        ], [], ['decompte.numero' => 'numéro', 'decompte.montant_ht' => 'montant HT', 'decompte.net_a_payer' => 'net à payer'])['decompte'];

        $data = array_map(fn ($v) => $v === '' ? null : $v, $data);
        $existant = $this->decompteId ? $this->marche->decomptes()->findOrFail($this->decompteId) : null;
        $paye = (float) ($existant?->encaissements()->sum('montant') ?? 0);
        // « Payé » et « Partiellement payé » découlent des encaissements : ils ne se choisissent pas.
        if (in_array($data['statut'], [StatutDecompte::Paye->value, StatutDecompte::PartiellementPaye->value], true) && $data['statut'] !== $existant?->statut->value) {
            $this->addError('decompte.statut', 'Ce statut est calculé : enregistrez un encaissement.');

            return;
        }
        if ($paye > 0 && $data['statut'] === StatutDecompte::Rejete->value) {
            $this->addError('decompte.statut', 'Ce décompte a des encaissements : annulez-les avant de le rejeter.');

            return;
        }
        if ((float) $data['net_a_payer'] + 0.5 < $paye) {
            $this->addError('decompte.net_a_payer', 'Le net à payer est inférieur au montant déjà encaissé ('.fcfa($paye).').');

            return;
        }

        if ($data['statut'] !== StatutDecompte::Rejete->value) {
            try {
                $service->verifier($this->marche->fresh(), (float) $data['montant_ht'], $data['attachement_id'] ? (int) $data['attachement_id'] : null, $existant);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $champ => $messages) {
                    $this->addError('decompte.'.$champ, $messages[0]);
                }

                return;
            }
        }

        $decompte = $this->marche->decomptes()->updateOrCreate(['id' => $this->decompteId], $data);
        if ($paye > 0) {
            $service->synchroniser($decompte);
        }
        $this->modalDecompte = false;
        $this->succes('Décompte enregistré.');
    }

    /** Montant HT saisi : propose le net à payer selon les taux du marché. */
    public function updatedDecompteMontantHt($valeur): void
    {
        $this->decompte['net_a_payer'] = is_numeric($valeur) ? $this->marche->netAPayer((float) $valeur) : '';
    }

    /** Attachement choisi : reprend son montant (sauf pour un décompte déjà chiffré). */
    public function updatedDecompteAttachementId($id): void
    {
        $att = $id && ! $this->decompteId ? $this->attachementsAFacturer()->firstWhere('id', (int) $id) : null;
        if ($att) {
            $this->decompte['montant_ht'] = (float) $att->montant_periode;
            $this->updatedDecompteMontantHt($att->montant_periode);
        }
    }

    public function genererDecompte(int $attachementId, DecompteService $service): void
    {
        $this->authorize('marches.manage');
        $att = $this->attachementsAFacturer()->firstWhere('id', $attachementId);
        abort_unless($att, 404);
        try {
            $decompte = $service->genererDepuisAttachement($att);
        } catch (ValidationException $e) {
            $this->erreur($e->validator->errors()->first());

            return;
        }
        $this->succes("Décompte n°{$decompte->numero} créé : ".fcfa($decompte->montant_ht).' HT.');
    }

    public function creerAvenant(AvenantService $service)
    {
        $this->authorize('marches.manage');

        return $this->redirectRoute('marches.avenant', [$this->marche, $service->creer($this->marche, auth()->user())], navigate: true);
    }

    /** Attachements validés des chantiers du marché, sans décompte en cours. */
    private function attachementsAFacturer(): Collection
    {
        return Attachement::valides()->with(['chantier', 'decomptes'])
            ->whereHas('chantier', fn ($q) => $q->where('marche_id', $this->marche->id))
            ->orderBy('chantier_id')->orderBy('numero')->get()
            ->filter(fn (Attachement $a) => $a->decompteActif() === null)->values();
    }

    public function ouvrirEncaissements(Decompte $decompte): void
    {
        abort_unless($decompte->marche_id === $this->marche->id, 404);
        $this->resetValidation();
        $this->encaissementsId = $decompte->id;
        $this->encaissement = [
            'date_encaissement' => now()->toDateString(), 'montant' => $decompte->reste_a_encaisser ?: '',
            'mode_paiement' => ModePaiement::Virement->value, 'reference' => '',
        ];
        $this->modalEncaissements = true;
    }

    public function encaisser(DecompteService $service): void
    {
        $this->authorize('marches.manage');
        $decompte = $this->marche->decomptes()->findOrFail($this->encaissementsId);
        $data = $this->validate([
            'encaissement.date_encaissement' => 'required|date|before_or_equal:today',
            'encaissement.montant' => 'required|numeric|min:1',
            'encaissement.mode_paiement' => ['nullable', Rule::enum(ModePaiement::class)],
            'encaissement.reference' => 'nullable|string|max:100',
        ], [], ['encaissement.date_encaissement' => 'date', 'encaissement.montant' => 'montant'])['encaissement'];
        try {
            $service->encaisser($decompte, $data, auth()->user());
        } catch (ValidationException $e) {
            $this->addError('encaissement.montant', $e->validator->errors()->first());

            return;
        }
        $this->ouvrirEncaissements($decompte->fresh());
        $this->succes('Encaissement enregistré.');
    }

    public function annulerEncaissement(int $id, DecompteService $service): void
    {
        $this->authorize('marches.manage');
        $decompte = $this->marche->decomptes()->findOrFail($this->encaissementsId);
        $service->annulerEncaissement($decompte->encaissements()->findOrFail($id));
        $this->ouvrirEncaissements($decompte->fresh());
        $this->succes('Encaissement annulé.');
    }

    public function supprimerDecompte(Decompte $decompte): void
    {
        $this->authorize('marches.manage');
        abort_unless($decompte->marche_id === $this->marche->id, 404);
        if ($decompte->encaissements()->exists()) {
            $this->erreur('Ce décompte a des encaissements : suppression impossible.');

            return;
        }
        $decompte->delete();
        $this->succes('Décompte supprimé.');
    }

    public function render()
    {
        $this->marche->load(['client', 'decomptes.encaissements', 'decomptes.attachement.chantier', 'avenants', 'chantiers.taches', 'chantiers.chef']);

        return view('livewire.marches.show', [
            'aFacturer' => $this->attachementsAFacturer(),
            'decompteOuvert' => $this->modalEncaissements ? $this->marche->decomptes->firstWhere('id', $this->encaissementsId) : null,
        ])->title($this->marche->reference);
    }
}

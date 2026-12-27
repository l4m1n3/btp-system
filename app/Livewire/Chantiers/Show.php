<?php

namespace App\Livewire\Chantiers;

use App\Enums\StatutDecompte;
use App\Enums\StatutDepense;
use App\Enums\StatutTache;
use App\Livewire\Concerns\Notifie;
use App\Models\AttachementLigne;
use App\Models\Chantier;
use App\Models\Decompte;
use App\Models\Devis;
use App\Models\DevisLigne;
use App\Models\Tache;
use App\Services\Devis\CalculDevis;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;

class Show extends Component
{
    use FormulaireChantier, Notifie;

    public Chantier $chantier;

    #[Url]
    public string $onglet = 'apercu';

    // Tâches du planning
    public bool $modalTache = false;

    public ?int $tacheId = null;

    public array $tache = [];

    /** @var array<int,int> avancements saisis en ligne : tache_id => % */
    public array $avancements = [];

    // Devis : sites d'exécution
    public string $nouveauSite = '';

    // Devis : correction d'une ligne
    public bool $modalLigne = false;

    public ?int $ligneId = null;

    public array $ligne = [];

    public function mount(Chantier $chantier): void
    {
        $this->authorize('chantier.voir', $chantier);
        $this->chantier = $chantier;
        $this->chargerAvancements();
    }

    /** mount() ne s'exécute qu'à l'ouverture : le droit est revérifié à chaque action. */
    public function hydrate(): void
    {
        $this->authorize('chantier.voir', $this->chantier);
    }

    private function chargerAvancements(): void
    {
        $this->avancements = $this->chantier->taches()->pluck('avancement', 'id')->all();
    }

    public function nouvelleTache(): void
    {
        $this->authorize('chantier.suivre', $this->chantier);
        $this->resetValidation();
        $this->tacheId = null;
        $this->tache = [
            'libelle' => '', 'responsable' => '', 'date_debut_prevue' => $this->chantier->date_debut?->toDateString() ?? now()->toDateString(),
            'date_fin_prevue' => '', 'cout_prevu' => 0, 'avancement' => 0, 'statut' => StatutTache::Planifie->value,
            'ordre' => ($this->chantier->taches()->max('ordre') ?? 0) + 1, 'note' => '',
        ];
        $this->modalTache = true;
    }

    public function modifierTache(Tache $tache): void
    {
        $this->authorize('chantier.suivre', $this->chantier);
        abort_unless($tache->chantier_id === $this->chantier->id, 404);
        $this->resetValidation();
        $this->tacheId = $tache->id;
        $this->tache = collect($tache->only(['libelle', 'responsable', 'date_debut_prevue', 'date_fin_prevue', 'cout_prevu', 'avancement', 'statut', 'ordre', 'note']))
            ->map(fn ($v) => $v instanceof \BackedEnum ? $v->value : ($v instanceof \DateTimeInterface ? $v->format('Y-m-d') : ($v ?? '')))->all();
        $this->modalTache = true;
    }

    public function enregistrerTache(): void
    {
        $this->authorize('chantier.suivre', $this->chantier);
        $data = $this->validate([
            'tache.libelle' => 'required|string|max:255',
            'tache.responsable' => 'nullable|string|max:255',
            'tache.date_debut_prevue' => 'required|date',
            'tache.date_fin_prevue' => 'required|date|after_or_equal:tache.date_debut_prevue',
            'tache.cout_prevu' => 'required|numeric|min:0',
            'tache.avancement' => 'required|integer|between:0,100',
            'tache.statut' => ['required', Rule::enum(StatutTache::class)],
            'tache.ordre' => 'nullable|integer|min:0',
            'tache.note' => 'nullable|string',
        ], [], ['tache.date_fin_prevue' => 'fin prévue', 'tache.cout_prevu' => 'coût prévu'])['tache'];

        $this->chantier->taches()->updateOrCreate(['id' => $this->tacheId], array_map(fn ($v) => $v === '' ? null : $v, $data));
        $this->modalTache = false;
        $this->chargerAvancements();
        $this->succes('Tâche enregistrée.');
    }

    public function supprimerTache(Tache $tache): void
    {
        $this->authorize('chantier.suivre', $this->chantier);
        abort_unless($tache->chantier_id === $this->chantier->id, 404);
        $tache->delete();
        $this->chargerAvancements();
        $this->succes('Tâche supprimée.');
    }

    /** Enregistre en une fois les avancements modifiés dans le tableau du planning. */
    public function enregistrerAvancements(): void
    {
        $this->authorize('chantier.suivre', $this->chantier);
        $this->validate(['avancements.*' => 'required|integer|between:0,100'], [], ['avancements.*' => 'avancement']);
        DB::transaction(function () {
            foreach ($this->chantier->taches()->get() as $t) {
                if (isset($this->avancements[$t->id]) && (int) $this->avancements[$t->id] !== $t->avancement) {
                    $t->update(['avancement' => (int) $this->avancements[$t->id]]);
                }
            }
        });
        $this->chargerAvancements();
        $this->succes('Avancement mis à jour.');
    }

    public function modifierLigne(DevisLigne $ligne): void
    {
        $this->authorize('devis.manage');
        $devis = $this->chantier->devis;
        abort_unless($devis && $ligne->devis_id === $devis->id, 404);
        if ($devis->estVerrouille()) {
            $this->erreur('Un attachement est validé ou un avenant signé : le devis ne peut plus être modifié. Passez par un avenant.');

            return;
        }
        $this->resetValidation();
        $this->ligneId = $ligne->id;
        $this->ligne = [
            'numero' => (string) $ligne->numero, 'designation' => $ligne->designation, 'unite' => (string) $ligne->unite,
            'quantite' => $ligne->quantite === null ? '' : rtrim(rtrim((string) $ligne->quantite, '0'), '.'),
            'prix_unitaire' => $ligne->prix_unitaire === null ? '' : rtrim(rtrim((string) $ligne->prix_unitaire, '0'), '.'),
            'poste' => $ligne->estPoste(),
        ];
        $this->modalLigne = true;
    }

    public function enregistrerLigne(): void
    {
        $this->authorize('devis.manage');
        $ligne = $this->chantier->devis?->lignes()->findOrFail($this->ligneId);
        abort_if($this->chantier->devis->estVerrouille(), 403);
        $data = $this->validate([
            'ligne.numero' => 'nullable|string|max:30',
            'ligne.designation' => 'required|string|max:5000',
            'ligne.unite' => 'nullable|string|max:20',
            'ligne.quantite' => 'nullable|numeric|min:0',
            'ligne.prix_unitaire' => 'nullable|numeric|min:0',
        ], [], ['ligne.quantite' => 'quantité', 'ligne.prix_unitaire' => 'prix unitaire', 'ligne.designation' => 'désignation'])['ligne'];
        $maj = ['numero' => $data['numero'] ?: null, 'designation' => $data['designation']];
        if ($ligne->estPoste()) {
            $maj += [
                'unite' => $data['unite'] ?: null,
                'quantite' => CalculDevis::nombre($data['quantite'] ?? null),
                'prix_unitaire' => CalculDevis::nombre($data['prix_unitaire'] ?? null),
            ];
        }
        $ligne->update($maj);
        $this->modalLigne = false;
        $this->succes('Ligne du devis modifiée.');
    }

    /** La TVA reste corrigeable tant qu'aucun décompte ne s'appuie sur ce devis. */
    public function changerTva($taux): void
    {
        $this->authorize('devis.manage');
        $devis = $this->chantier->devis;
        abort_unless($devis, 404);
        $taux = CalculDevis::nombre($taux);
        if ($taux === null || $taux < 0 || $taux > 100) {
            $this->erreur('Taux de TVA invalide.');

            return;
        }
        if (Decompte::where('statut', '!=', StatutDecompte::Rejete)->whereHas('attachement', fn ($q) => $q->where('chantier_id', $this->chantier->id))->exists()) {
            $this->erreur('Un décompte s\'appuie sur ce devis : la TVA ne peut plus être modifiée.');

            return;
        }
        $devis->update(['taux_tva' => $taux]);
        $this->succes('TVA du devis : '.$devis->tauxTvaTexte().' %.');
    }

    /** Site ajouté au devis : une colonne de saisie de plus dans les attachements. */
    public function ajouterSite(): void
    {
        $devis = $this->devisModifiable();
        if (! $devis) {
            return;
        }
        $this->nouveauSite = trim($this->nouveauSite);
        $this->validate(['nouveauSite' => [
            'required', 'string', 'max:60', Rule::unique('devis_sites', 'nom')->where('devis_id', $devis->id),
        ]], ['nouveauSite.unique' => 'Ce site existe déjà.'], ['nouveauSite' => 'nom du site']);
        $devis->sites()->create(['nom' => $this->nouveauSite, 'ordre' => (int) $devis->sites()->max('ordre') + 1]);
        $this->nouveauSite = '';
        $this->succes('Site ajouté.');
    }

    public function supprimerSite(int $siteId): void
    {
        $devis = $this->devisModifiable();
        if (! $devis) {
            return;
        }
        $utilise = AttachementLigne::whereHas('attachement', fn ($q) => $q->where('chantier_id', $this->chantier->id))
            ->whereNotNull('quantites_sites')->get()
            ->contains(fn ($l) => (float) ($l->quantites_sites[$siteId] ?? 0) != 0.0);
        if ($utilise) {
            $this->erreur('Des quantités sont saisies pour ce site : videz-les d\'abord dans l\'attachement.');

            return;
        }
        $devis->sites()->whereKey($siteId)->delete();
        $this->succes('Site retiré.');
    }

    private function devisModifiable(): ?Devis
    {
        $this->authorize('devis.manage');
        $devis = $this->chantier->devis;
        abort_unless($devis, 404);
        if ($devis->estVerrouille()) {
            $this->erreur('Un attachement est validé ou un avenant signé : les sites ne peuvent plus être modifiés.');

            return null;
        }

        return $devis;
    }

    public function supprimerDevis(): void
    {
        $this->authorize('devis.manage');
        if ($this->chantier->attachements()->exists()) {
            $this->erreur('Supprimez d\'abord les attachements de ce chantier.');

            return;
        }
        if ($this->chantier->devis?->avenantLignes()->exists()) {
            $this->erreur('Un avenant modifie ce devis : retirez d\'abord ses lignes.');

            return;
        }
        $this->chantier->devis()->delete();
        $this->succes('Devis supprimé.');
    }

    public function render()
    {
        $c = $this->chantier->load(['marche.client', 'chef', 'taches']);
        $data = ['listes' => $this->listesFormulaire()];

        if ($this->onglet === 'apercu' || $this->onglet === 'finances') {
            $parCategorie = $c->depenses()->validees()
                ->join('categories_depenses', 'categories_depenses.id', '=', 'depenses.categorie_id')
                ->selectRaw('categories_depenses.nom as categorie, SUM(depenses.montant) as total, COUNT(*) as nb')
                ->groupBy('categories_depenses.nom')->orderByDesc('total')->get();
            $materiaux = $c->mouvementsStock()->with('article')->where('type', 'sortie')->latest('date_mouvement')->get();
            $data += [
                'parCategorie' => $parCategorie,
                'materiaux' => $materiaux,
                'achatsStockes' => $achatsStockes = $c->achatsStockes(),
                'totalDepenses' => (float) $parCategorie->sum('total') - $achatsStockes,
                'totalMateriaux' => $materiaux->sum(fn ($m) => $m->valeur),
                'enAttente' => (float) $c->depenses()->where('statut', StatutDepense::EnAttente)->sum('montant'),
                'parTache' => $c->depenses()->validees()->whereNotNull('tache_id')->selectRaw('tache_id, SUM(montant) as total')->groupBy('tache_id')->pluck('total', 'tache_id'),
            ];
        }
        if ($this->onglet === 'depenses') {
            $data['depenses'] = $c->depenses()->with(['categorie', 'tache', 'fournisseur'])->latest('date_depense')->latest('id')->limit(200)->get();
        }
        if ($this->onglet === 'devis') {
            $devis = $c->devis()->with('sites')->first()?->setRelation('chantier', $c)->appliquerAvenants();
            $attachements = $c->attachements()->with('validePar')->get();
            $dernier = $attachements->filter->estValide()->sortByDesc('numero')->first();
            $data += [
                'devis' => $devis,
                'attachements' => $attachements,
                'dernierValide' => $dernier,
                'calcul' => $devis?->calculer($dernier?->quantites() ?? []),
                'devisVerrouille' => (bool) $devis?->estVerrouille(),
                'tvaMarche' => $devis?->tauxTvaMarcheDifferent(),
                'brouillon' => $attachements->first(fn ($a) => ! $a->estValide()),
            ];
        }
        if ($this->onglet === 'journal') {
            $data['rapports'] = $c->rapports()->with(['auteur', 'lignes'])->limit(60)->get();
        }
        if ($this->onglet === 'ressources') {
            $data['employes'] = $c->employes()->actifs()->orderBy('nom')->get();
            $data['materiels'] = $c->materiels()->orderBy('designation')->get();
        }

        return view('livewire.chantiers.show', $data)->title($c->nom);
    }
}

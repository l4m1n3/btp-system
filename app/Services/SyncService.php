<?php

namespace App\Services;

use App\Enums\EtatMateriel;
use App\Enums\ModePaiement;
use App\Models\Article;
use App\Models\Chantier;
use App\Models\Conge;
use App\Models\Depense;
use App\Models\Materiel;
use App\Models\Pointage;
use App\Models\RapportJournalier;
use App\Models\Tache;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Applique une saisie faite hors-ligne (mode terrain), avec les mêmes règles que le web et l'API.
 * Chaque méthode renvoie un petit résumé affiché dans l'historique de l'appareil.
 */
class SyncService
{
    public const TYPES = [
        'journal', 'pointage', 'depense', 'avancement', 'sortie_stock',      // terrain
        'depense_decision',                                                   // direction, comptable
        'conge', 'conge_decision', 'avance',                                  // RH
        'entree_stock', 'inventaire', 'materiel_etat', 'materiel_affectation', 'maintenance', // logistique
    ];

    public function __construct(
        private JournalService $journal,
        private DepenseService $depenses,
        private StockService $stock,
        private RhService $rh,
        private MaterielService $materiels,
    ) {}

    public function traiter(User $user, string $type, array $payload, ?UploadedFile $justificatif = null): array
    {
        return match ($type) {
            'journal' => $this->journal($user, $payload),
            'pointage' => $this->pointage($user, $payload),
            'depense' => $this->depense($user, $payload, $justificatif),
            'avancement' => $this->avancement($user, $payload),
            'sortie_stock' => $this->sortieStock($user, $payload),
            'depense_decision' => $this->depenseDecision($user, $payload),
            'conge' => $this->conge($user, $payload),
            'conge_decision' => $this->congeDecision($user, $payload),
            'avance' => $this->avance($user, $payload),
            'entree_stock' => $this->entreeStock($user, $payload),
            'inventaire' => $this->inventaire($user, $payload),
            'materiel_etat' => $this->materielEtat($user, $payload),
            'materiel_affectation' => $this->materielAffectation($user, $payload),
            'maintenance' => $this->maintenance($user, $payload),
        };
    }

    private function chantier(array $payload): Chantier
    {
        $chantier = Chantier::find($payload['chantier_id'] ?? null);
        if (! $chantier) {
            $this->refuser(422, "Le chantier de cette saisie n'existe plus.");
        }

        return $chantier;
    }

    private function journal(User $user, array $payload): array
    {
        $chantier = $this->chantier($payload);
        Gate::forUser($user)->authorize('chantier.suivre', $chantier);

        $existant = RapportJournalier::where('chantier_id', $chantier->id)->whereDate('date_rapport', $payload['date_rapport'] ?? null)->first();
        if ($existant && empty($payload['remplacer'])) {
            // Conflit : quelqu'un a déjà rédigé le rapport de ce jour. L'appareil propose de le remplacer.
            $this->refuser(409, 'Un rapport existe déjà pour ce chantier à cette date.', ['conflit' => 'journal_existant']);
        }

        $data = Validator::make($payload, JournalService::regles($chantier, $existant))->validate();
        $rapport = $this->journal->enregistrer($chantier, $data, $user, $existant);

        return ['message' => 'Rapport du '.$rapport->date_rapport->format('d/m/Y').($existant ? ' remplacé.' : ' enregistré.'), 'id' => $rapport->id];
    }

    private function pointage(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('pointage.saisir');
        // Même périmètre que l'écran Pointage : chantiers actifs visibles, ou « siège » (employés non affectés).
        if (($payload['chantier_id'] ?? null) === 'siege') {
            if (! $user->voitTousLesChantiers()) {
                $this->refuser(403, "Vous n'êtes pas autorisé à pointer le siège.");
            }
            $chantier = null;
            $ids = Pointage::employesDuJour(null, $payload['date'] ?? null)->pluck('id')->all();
        } else {
            $chantier = Chantier::visiblePour($user)->actifs()->find($payload['chantier_id'] ?? null);
            if (! $chantier) {
                $this->refuser(403, "Ce chantier n'est pas (ou plus) accessible pour le pointage.");
            }
            $ids = Pointage::employesDuJour($chantier->id, $payload['date'] ?? null)->pluck('id')->all();
        }

        $data = Validator::make($payload, [
            'date' => 'required|date|before_or_equal:today',
            'pointages' => 'required|array|min:1',
            'pointages.*.employe_id' => ['required', 'integer', Rule::in($ids)],
            'pointages.*.present' => 'required|boolean',
            'pointages.*.heures_sup' => 'nullable|numeric|between:0,12',
            'pointages.*.observation' => 'nullable|string|max:255',
        ], ['pointages.*.employe_id.in' => "Un employé n'est plus affecté ici, ou il est déjà pointé ailleurs ce jour-là."])->validate();

        DB::transaction(function () use ($data, $chantier, $user) {
            foreach ($data['pointages'] as $p) {
                Pointage::pour((int) $p['employe_id'], $data['date'])->fill([
                    'chantier_id' => $chantier?->id, 'present' => $p['present'],
                    'heures_sup' => $p['present'] ? ($p['heures_sup'] ?? 0) : 0,
                    'observation' => ($p['observation'] ?? null) ?: null, 'saisi_par' => $user->id,
                ])->save();
            }
        });

        return ['message' => count($data['pointages']).' pointage(s) enregistré(s).'];
    }

    private function depense(User $user, array $payload, ?UploadedFile $justificatif): array
    {
        Gate::forUser($user)->authorize('depenses.create');
        $data = Validator::make($payload, [
            ...DepenseService::regles(),
            'mode_paiement' => ['required', Rule::enum(ModePaiement::class)],
        ])->validate();
        $depense = $this->depenses->enregistrer($data, $user, $justificatif);

        return ['message' => 'Dépense « '.$depense->libelle.' » enregistrée ('.$depense->statut->label().').', 'id' => $depense->id];
    }

    private function avancement(User $user, array $payload): array
    {
        $chantier = $this->chantier($payload);
        Gate::forUser($user)->authorize('chantier.suivre', $chantier);
        $data = Validator::make($payload, [
            'tache_id' => ['required', Rule::exists('taches', 'id')->where('chantier_id', $chantier->id)],
            'avancement' => 'required|integer|between:0,100',
        ])->validate();

        $tache = Tache::lockForUpdate()->findOrFail($data['tache_id']);
        // Saisie potentiellement ancienne : on ne fait jamais reculer un avancement saisi entre-temps.
        if ((int) $data['avancement'] <= $tache->avancement) {
            return ['message' => "« {$tache->libelle} » : déjà à {$tache->avancement} %, non modifié."];
        }
        $tache->update(['avancement' => (int) $data['avancement']]);

        return ['message' => "« {$tache->libelle} » passée à {$tache->avancement} %."];
    }

    private function sortieStock(User $user, array $payload): array
    {
        $chantier = $this->chantier($payload);
        if (Gate::forUser($user)->none(['logistique.manage', 'stock.sortie'])) {
            $this->refuser(403, "Vous n'êtes pas autorisé à sortir du stock.");
        }
        Gate::forUser($user)->authorize('chantier.voir', $chantier);
        $data = Validator::make($payload, [
            'article_id' => 'required|exists:articles,id',
            'quantite' => 'required|numeric|gt:0',
            'date_mouvement' => 'nullable|date|before_or_equal:today',
            'reference' => 'nullable|string|max:100',
            'observation' => 'nullable|string|max:255',
        ])->validate();

        $article = Article::findOrFail($data['article_id']);
        $this->stock->sortie($article, (float) $data['quantite'], $chantier->id, [
            'date_mouvement' => $data['date_mouvement'] ?? now()->toDateString(),
            'reference' => ($data['reference'] ?? null) ?: null,
            'observation' => ($data['observation'] ?? null) ?: null,
            'saisi_par' => $user->id,
        ]);

        return ['message' => "Sortie de {$data['quantite']} {$article->unite} de « {$article->designation} »."];
    }

    // ---------------- Direction / comptabilité ----------------

    private function depenseDecision(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('depenses.valider');
        $data = Validator::make($payload, [
            'depense_id' => 'required|exists:depenses,id',
            'decision' => 'required|in:valider,rejeter',
            'motif' => 'required_if:decision,rejeter|nullable|string|max:255',
        ])->validate();
        $depense = Depense::findOrFail($data['depense_id']);
        $data['decision'] === 'valider'
            ? $this->depenses->valider($depense, $user)
            : $this->depenses->rejeter($depense, $user, $data['motif']);

        return ['message' => 'Dépense « '.$depense->libelle.' » '.($data['decision'] === 'valider' ? 'validée.' : 'rejetée.')];
    }

    // ---------------- RH ----------------

    private function conge(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('rh.manage');
        $data = Validator::make($payload, RhService::reglesConge())->validate();
        $conge = $this->rh->enregistrerConge($data, $user);

        return ['message' => $conge->type->label().' du '.$conge->date_debut->format('d/m/Y').' au '.$conge->date_fin->format('d/m/Y').' enregistré ('.$conge->statut->label().').'];
    }

    private function congeDecision(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('rh.manage');
        $data = Validator::make($payload, ['conge_id' => 'required|exists:conges,id', 'approuve' => 'required|boolean'])->validate();
        $this->rh->traiterConge(Conge::findOrFail($data['conge_id']), (bool) $data['approuve'], $user);

        return ['message' => 'Congé '.($data['approuve'] ? 'approuvé.' : 'refusé.')];
    }

    private function avance(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('rh.manage');
        $data = Validator::make($payload, RhService::reglesAvance())->validate();
        $avance = $this->rh->enregistrerAvance($data);

        return ['message' => 'Avance de '.number_format((float) $avance->montant, 0, ',', ' ').' F enregistrée (retenue '.$avance->periode_retenue.').'];
    }

    // ---------------- Logistique ----------------

    private function entreeStock(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('logistique.manage');
        $data = Validator::make($payload, [
            'article_id' => 'required|exists:articles,id',
            'quantite' => 'required|numeric|gt:0',
            'prix_unitaire' => 'required|numeric|min:0',
            'fournisseur_id' => 'nullable|exists:fournisseurs,id',
            'creer_achat' => 'nullable|boolean',
            'date_mouvement' => 'required|date|before_or_equal:today',
            'reference' => 'nullable|string|max:100',
            'observation' => 'nullable|string|max:255',
        ])->validate();
        $article = Article::findOrFail($data['article_id']);
        $this->stock->receptionner($article, (float) $data['quantite'], (float) $data['prix_unitaire'], $this->attributsMouvement($data, $user), $user, ! empty($data['creer_achat']) ? 'nouveau' : 'aucun');

        return ['message' => "Entrée de {$data['quantite']} {$article->unite} de « {$article->designation} »."];
    }

    private function inventaire(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('logistique.manage');
        $data = Validator::make($payload, [
            'article_id' => 'required|exists:articles,id',
            'quantite' => 'required|numeric|not_in:0',
            'date_mouvement' => 'required|date|before_or_equal:today',
            'reference' => 'nullable|string|max:100',
            'observation' => 'nullable|string|max:255',
        ])->validate();
        $article = Article::findOrFail($data['article_id']);
        $this->stock->ajustement($article, (float) $data['quantite'], $this->attributsMouvement($data, $user));

        return ['message' => "Ajustement d'inventaire de {$data['quantite']} {$article->unite} sur « {$article->designation} »."];
    }

    private function attributsMouvement(array $data, User $user): array
    {
        return [
            'date_mouvement' => $data['date_mouvement'],
            'reference' => ($data['reference'] ?? null) ?: null,
            'observation' => ($data['observation'] ?? null) ?: null,
            'fournisseur_id' => ($data['fournisseur_id'] ?? null) ?: null,
            'saisi_par' => $user->id,
        ];
    }

    private function materielEtat(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('logistique.manage');
        $data = Validator::make($payload, ['materiel_id' => 'required|exists:materiels,id', 'etat' => ['required', Rule::enum(EtatMateriel::class)]])->validate();
        $materiel = Materiel::findOrFail($data['materiel_id']);
        $etat = $this->materiels->changerEtat($materiel, EtatMateriel::from($data['etat']));

        return ['message' => "{$materiel->code} : {$etat->label()}."];
    }

    private function materielAffectation(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('logistique.manage');
        $data = Validator::make($payload, [
            'materiel_id' => 'required|exists:materiels,id',
            'chantier_id' => 'nullable|exists:chantiers,id',   // vide = retour au parc
            'date_debut' => 'required|date',
        ])->validate();
        $materiel = Materiel::findOrFail($data['materiel_id']);
        if (empty($data['chantier_id'])) {
            $this->materiels->liberer($materiel, $data['date_debut']);

            return ['message' => "{$materiel->code} retourné au parc."];
        }
        $this->materiels->affecter($materiel, (int) $data['chantier_id'], $data['date_debut']);

        return ['message' => "{$materiel->code} affecté au chantier."];
    }

    private function maintenance(User $user, array $payload): array
    {
        Gate::forUser($user)->authorize('logistique.manage');
        $data = Validator::make($payload, [...MaterielService::reglesMaintenance(), 'materiel_id' => 'required|exists:materiels,id'])->validate();
        $materiel = Materiel::findOrFail($data['materiel_id']);
        $this->materiels->maintenance($materiel, $data, $user);

        return ['message' => "Maintenance de {$materiel->code} enregistrée."];
    }

    private function refuser(int $statut, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['message' => $message, ...$extra], $statut));
    }
}

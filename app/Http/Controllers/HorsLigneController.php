<?php

namespace App\Http\Controllers;

use App\Enums\EtatMateriel;
use App\Enums\ModePaiement;
use App\Enums\StatutConge;
use App\Enums\StatutDepense;
use App\Enums\TypeConge;
use App\Enums\TypeLigneJournal;
use App\Models\Article;
use App\Models\CategorieDepense;
use App\Models\Chantier;
use App\Models\Conge;
use App\Models\Depense;
use App\Models\Employe;
use App\Models\Fournisseur;
use App\Models\Materiel;
use App\Models\SyncOperation;
use App\Services\DepenseService;
use App\Services\SyncService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Mode terrain : saisie hors-ligne et synchronisation.
 * L'appareil télécharge les listes utiles (références), enregistre les saisies en local,
 * puis les envoie une par une à /hors-ligne/sync dès que la connexion revient.
 */
class HorsLigneController extends Controller
{
    /** Ouverte à tous les profils : chacun y trouve les saisies permises par ses droits. */
    public function terrain(): View
    {
        return view('terrain');
    }

    /** GET /hors-ligne/references — tout ce qu'il faut pour remplir les formulaires sans connexion. */
    public function references(Request $request): JsonResponse
    {
        $user = $request->user();
        $peut = fn (string $droit) => Gate::forUser($user)->allows($droit);
        $pointage = $peut('pointage.saisir');
        $rh = $peut('rh.manage');
        $logistique = $peut('logistique.manage');

        // Même périmètre que les écrans : le pointage (RH) liste les chantiers sans droit « chantiers.view ».
        $chantiers = Gate::forUser($user)->any(['chantiers.view', 'pointage.saisir', 'logistique.manage'])
            ? Chantier::visiblePour($user)->actifs()->orderBy('nom')
                ->with(['taches' => fn ($q) => $q->orderBy('id')])
                ->when($pointage, fn ($q) => $q->with(['employes' => fn ($e) => $e->actifs()->orderBy('nom')]))
                ->get()
            : collect();
        $employe = fn ($e) => ['id' => $e->id, 'matricule' => $e->matricule, 'nom' => $e->nom_complet, 'fonction' => $e->fonction];

        return response()->json([
            'utilisateur' => [
                'id' => $user->id,
                'nom' => $user->name,
                'role' => $user->role?->label(),
                'droits' => collect(array_keys(config('permissions')))->filter($peut)->values(),
                'suivi' => $chantiers->filter(fn ($c) => Gate::forUser($user)->allows('chantier.suivre', $c))->pluck('id')->values(),
                'siege' => $pointage && $user->voitTousLesChantiers(),
            ],
            'chantiers' => $chantiers->map(fn (Chantier $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'nom' => $c->nom,
                'taches' => $c->taches->map(fn ($t) => ['id' => $t->id, 'libelle' => $t->libelle, 'avancement' => $t->avancement])->values(),
                'employes' => $pointage ? $c->employes->map($employe)->values() : [],
            ])->values(),
            // Pointage du siège : employés actifs sans chantier.
            'employes_siege' => $pointage && $user->voitTousLesChantiers()
                ? Employe::actifs()->whereNull('chantier_id')->orderBy('nom')->get()->map($employe)->values() : [],
            'employes' => $rh ? Employe::actifs()->orderBy('nom')->get()->map($employe)->values() : [],
            'categories' => $peut('depenses.create')
                ? CategorieDepense::where('systeme', false)->orderBy('nom')->get(['id', 'nom', 'portee'])
                    ->map(fn ($c) => ['id' => $c->id, 'nom' => $c->nom, 'portee' => $c->portee->value])
                : [],
            'fournisseurs' => Gate::forUser($user)->any(['depenses.create', 'logistique.manage']) ? Fournisseur::orderBy('nom')->get(['id', 'nom']) : [],
            'modes_paiement' => ModePaiement::options(),
            'types_lignes' => TypeLigneJournal::options(),
            'types_conge' => TypeConge::options(),
            'etats_materiel' => EtatMateriel::options(),
            'articles' => Gate::forUser($user)->any(['logistique.manage', 'stock.sortie'])
                ? Article::orderBy('designation')->get(['id', 'code', 'designation', 'unite', 'stock_actuel', 'cout_moyen'])
                : [],
            'materiels' => $logistique
                ? Materiel::with('chantier:id,nom')->orderBy('code')->get()->map(fn ($m) => [
                    'id' => $m->id, 'code' => $m->code, 'designation' => $m->designation,
                    'etat' => $m->etat->value, 'chantier_id' => $m->chantier_id, 'chantier' => $m->chantier?->nom,
                ])->values()
                : [],
            // Décisions possibles hors-ligne : dépenses et congés en attente.
            'depenses_a_valider' => $peut('depenses.valider')
                ? Depense::with(['chantier:id,nom', 'categorie:id,nom', 'saisiPar:id,name'])->where('statut', StatutDepense::EnAttente)
                    ->latest('date_depense')->limit(300)->get()
                    ->reject(fn ($d) => DepenseService::blocageValidation($d, $user) !== null)->map(fn ($d) => [
                        'id' => $d->id, 'libelle' => $d->libelle, 'montant' => (float) $d->montant, 'date' => $d->date_depense->toDateString(),
                        'chantier' => $d->chantier?->nom ?? 'Interne', 'categorie' => $d->categorie?->nom, 'auteur' => $d->saisiPar?->name,
                    ])->values()
                : [],
            'conges_en_attente' => $rh
                ? Conge::with('employe')->where('statut', StatutConge::Demande)->orderBy('date_debut')->limit(200)->get()->map(fn ($c) => [
                    'id' => $c->id, 'employe' => $c->employe?->nom_complet, 'type' => $c->type->label(),
                    'date_debut' => $c->date_debut->toDateString(), 'date_fin' => $c->date_fin->toDateString(), 'motif' => $c->motif,
                ])->values()
                : [],
            'csrf' => csrf_token(),
            'genere_le' => now()->toIso8601String(),
        ]);
    }

    /** GET /hors-ligne/csrf — renouvelle le jeton CSRF (session expirée puis rétablie par « rester connecté »). */
    public function csrf(Request $request): JsonResponse
    {
        return response()->json(['csrf' => csrf_token(), 'utilisateur_id' => $request->user()->id]);
    }

    /** POST /hors-ligne/sync — applique UNE saisie ; renvoyer la même saisie (même uuid) ne la duplique pas. */
    public function sync(Request $request, SyncService $sync): JsonResponse
    {
        $data = $request->validate([
            'uuid' => 'required|uuid',
            'type' => 'required|in:'.implode(',', SyncService::TYPES),
            'payload' => 'required|json',
            'saisi_le' => 'nullable|date',
            'justificatif' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ]);
        $user = $request->user();

        if ($deja = $this->dejaTraite($data['uuid'], $user->id)) {
            return $deja;
        }

        try {
            $resultat = DB::transaction(function () use ($sync, $user, $data, $request) {
                $resultat = $sync->traiter($user, $data['type'], json_decode($data['payload'], true) ?? [], $request->file('justificatif'));
                SyncOperation::create([
                    'uuid' => $data['uuid'], 'user_id' => $user->id, 'type' => $data['type'], 'resultat' => $resultat,
                    'saisi_le' => isset($data['saisi_le']) ? Carbon::parse($data['saisi_le']) : null,
                ]);

                return $resultat;
            });
        } catch (UniqueConstraintViolationException) {
            // Deux envois simultanés de la même saisie : le premier a gagné, celui-ci est annulé.
            return $this->dejaTraite($data['uuid'], $user->id) ?? abort(409);
        }

        return response()->json([...$resultat, 'uuid' => $data['uuid']], 201);
    }

    private function dejaTraite(string $uuid, int $userId): ?JsonResponse
    {
        $op = SyncOperation::where('uuid', $uuid)->first();
        if (! $op) {
            return null;
        }
        abort_unless($op->user_id === $userId, 409, 'Saisie déjà envoyée par un autre utilisateur.');

        return response()->json([...($op->resultat ?? []), 'uuid' => $uuid, 'deja_traite' => true]);
    }
}

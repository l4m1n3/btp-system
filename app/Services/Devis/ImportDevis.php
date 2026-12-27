<?php

namespace App\Services\Devis;

use App\Enums\StatutAttachement;
use App\Models\Attachement;
use App\Models\Chantier;
use App\Models\Devis;
use App\Models\DevisLigne;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Enregistre un ou plusieurs blocs lus par LecteurDevis comme devis d'un chantier. */
class ImportDevis
{
    /**
     * @param  list<array{bloc: array<string,mixed>, coefficient?: float|int}>  $selection
     *                                                                                      coefficient : nombre d'ouvrages identiques (ex. devis d'une borne fontaine × 2)
     */
    public function importer(Chantier $chantier, array $selection, User $auteur, ?string $fichier = null, bool $creerAttachement = false): Devis
    {
        if ($selection === []) {
            throw ValidationException::withMessages(['selection' => 'Choisissez au moins un devis à importer.']);
        }
        if ($chantier->attachements()->exists()) {
            throw ValidationException::withMessages(['selection' => 'Ce chantier a déjà des attachements : le devis ne peut plus être remplacé.']);
        }

        if ($chantier->devis?->avenantLignes()->exists()) {
            throw ValidationException::withMessages(['selection' => 'Un avenant modifie ce devis : il ne peut plus être remplacé.']);
        }

        return DB::transaction(function () use ($chantier, $selection, $auteur, $fichier, $creerAttachement) {
            $chantier->devis()->delete();
            $plusieurs = count($selection) > 1;
            $devis = $chantier->devis()->create([
                'intitule' => $plusieurs ? $chantier->nom : mb_strimwidth($selection[0]['bloc']['titre'] ?? $chantier->nom, 0, 250, '…'),
                'fichier_source' => $fichier ? mb_strimwidth($fichier, 0, 250, '…') : null,
                'total_fichier' => $plusieurs ? null : ($selection[0]['bloc']['total_fichier'] ?? null),
                'taux_tva' => $chantier->marche?->taux_tva ?? 19,
                'importe_par' => $auteur->id,
            ]);

            $ordre = 0;
            $realisees = [];
            $sites = [];      // nom du site => id
            foreach ($selection as $choix) {
                $bloc = $choix['bloc'];
                $coef = max(1, (float) ($choix['coefficient'] ?? 1));
                $racine = null;
                $decalage = 0;
                if ($plusieurs) {
                    // Chaque devis importé devient un chapitre (ex. « Borne fontaine × 2 »).
                    $racine = $devis->lignes()->create([
                        'type' => DevisLigne::TITRE,
                        'niveau' => 1,
                        'ordre' => ++$ordre,
                        'designation' => mb_strimwidth(($bloc['titre'] ?? $bloc['feuille']).($coef > 1 ? ' (× '.$this->format($coef).')' : ''), 0, 1000, '…'),
                    ]);
                    $decalage = 1;
                }
                foreach ($bloc['sites'] ?? [] as $nom) {
                    $sites[$nom] ??= $devis->sites()->create(['nom' => $nom, 'ordre' => count($sites) + 1])->id;
                }
                $ids = []; // index de ligne dans le bloc => id créé
                foreach ($bloc['lignes'] as $i => $l) {
                    $q = $l['quantite'] !== null ? round($l['quantite'] * $coef, 3) : null;
                    $ligne = $devis->lignes()->create([
                        'parent_id' => $l['parent'] !== null ? ($ids[$l['parent']] ?? $racine?->id) : $racine?->id,
                        'type' => $l['type'] === 'titre' ? DevisLigne::TITRE : DevisLigne::POSTE,
                        'niveau' => min(255, $l['niveau'] + $decalage),
                        'numero' => $l['numero'],
                        'designation' => $l['designation'],
                        'description' => $l['description'],
                        'unite' => $l['unite'] ? mb_substr($l['unite'], 0, 20) : null,
                        'quantite' => $l['type'] === 'poste' ? $q : null,
                        'prix_unitaire' => $l['prix_unitaire'],
                        'ordre' => ++$ordre,
                    ]);
                    $ids[$i] = $ligne->id;
                    if ($l['type'] === 'poste' && ($l['quantite_realisee'] ?? null) !== null) {
                        $realisees[$ligne->id]['quantite_cumulee'] = round($l['quantite_realisee'] * $coef, 3);
                    }
                    foreach ($l['quantites_sites'] ?? [] as $nom => $qs) {
                        $realisees[$ligne->id]['quantites_sites'][$sites[$nom]] = round($qs * $coef, 3);
                    }
                    if ($l['type'] === 'poste' && ($l['observation'] ?? null) !== null) {
                        $realisees[$ligne->id]['observation'] = $l['observation'];
                    }
                }
            }

            // Le fichier contenait une colonne « Qté réalisée » : attachement n°1 pré-rempli, en brouillon.
            if ($creerAttachement && $realisees !== []) {
                $att = Attachement::create([
                    'chantier_id' => $chantier->id,
                    'numero' => 1,
                    'date_attachement' => $selection[0]['bloc']['date_attachement'] ?? now()->toDateString(),
                    'statut' => StatutAttachement::Brouillon,
                    'saisi_par' => $auteur->id,
                    'observations' => 'Quantités réalisées reprises du fichier importé.',
                ]);
                foreach ($realisees as $id => $valeurs) {
                    $att->lignes()->create(['devis_ligne_id' => $id] + $valeurs + ['quantite_cumulee' => 0]);
                }
            }

            return $devis->load('lignes');
        });
    }

    private function format(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, ',', ' '), '0'), ',');
    }
}

<x-layouts.app>
    <x-slot:title>Saisie hors-ligne</x-slot:title>

<div x-data="terrain" x-cloak class="mx-auto max-w-3xl">
    <x-page-header title="Saisie hors-ligne" subtitle="Fonctionne sans connexion ni électricité réseau : chaque saisie est gardée sur l'appareil puis envoyée automatiquement.">
        <x-slot:actions>
            <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium"
                  :class="$store.reseau.enLigne ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-100 text-amber-800'">
                <span class="size-2 rounded-full" :class="$store.reseau.enLigne ? 'bg-emerald-500' : 'bg-amber-500'"></span>
                <span x-text="$store.reseau.enLigne ? 'En ligne' : 'Hors ligne'"></span>
            </span>
        </x-slot:actions>
    </x-page-header>

    {{-- Onglets --}}
    <div class="mb-4 flex gap-1 rounded-xl bg-slate-100 p-1 text-sm font-medium">
        <button type="button" x-on:click="onglet = 'saisir'" class="flex-1 rounded-lg px-3 py-2" :class="onglet === 'saisir' ? 'bg-white shadow-xs text-slate-900' : 'text-slate-500'">Saisir</button>
        <button type="button" x-on:click="onglet = 'attente'" class="flex-1 rounded-lg px-3 py-2" :class="onglet === 'attente' ? 'bg-white shadow-xs text-slate-900' : 'text-slate-500'">
            En attente <span x-show="items.length" class="ml-1 rounded-full px-1.5 text-xs" :class="aCorriger ? 'bg-red-100 text-red-700' : 'bg-brand-100 text-brand-700'" x-text="items.length"></span>
        </button>
        <button type="button" x-on:click="onglet = 'historique'" class="flex-1 rounded-lg px-3 py-2" :class="onglet === 'historique' ? 'bg-white shadow-xs text-slate-900' : 'text-slate-500'">Envoyées</button>
    </div>

    <div x-show="chargement" class="py-10 text-center text-sm text-slate-500">Chargement…</div>
    <div x-show="!chargement && erreurRefs" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800" x-text="erreurRefs"></div>

    {{-- ===================== SAISIR ===================== --}}
    <section x-show="!chargement && refs && onglet === 'saisir'">
        <p x-show="refs && !form" class="mb-3 text-xs text-slate-500">
            Listes à jour au <span x-text="fmtDate(refs?.genere_le)"></span> · <span x-text="refs?.chantiers.length"></span> chantier(s).
        </p>

        {{-- Décisions en attente (direction, comptable, RH) --}}
        <div x-show="!form && depensesAValider.length" class="mb-5 rounded-xl border border-slate-200 bg-white shadow-xs">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-4 py-3">
                <h2 class="font-semibold text-slate-900">Dépenses à valider <span class="ml-1 rounded-full bg-amber-100 px-2 text-xs text-amber-800" x-text="depensesAValider.length"></span></h2>
                <div class="flex items-center gap-2">
                    <input x-model="filtre" class="form-input w-40 py-1" placeholder="Filtrer…">
                    <x-btn size="sm" variant="success" x-on:click="validerTout()">Tout valider</x-btn>
                </div>
            </div>
            <div class="max-h-96 divide-y divide-slate-100 overflow-y-auto">
                <template x-for="d in depensesAValider" :key="d.id">
                    <div class="flex flex-wrap items-center gap-3 px-4 py-2.5">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium" x-text="d.libelle"></p>
                            <p class="text-xs text-slate-500" x-text="d.date.split('-').reverse().join('/') + ' · ' + d.chantier + ' · ' + (d.categorie || '') + (d.auteur ? ' · ' + d.auteur : '')"></p>
                        </div>
                        <span class="text-sm font-semibold whitespace-nowrap" x-text="fmtMontant(d.montant)"></span>
                        <div class="flex gap-1.5">
                            <x-btn size="sm" variant="success" x-on:click="validerDepense(d)">Valider</x-btn>
                            <x-btn size="sm" variant="secondary" x-on:click="rejeterDepense(d)">Rejeter</x-btn>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <div x-show="!form && congesEnAttente.length" class="mb-5 rounded-xl border border-slate-200 bg-white shadow-xs">
            <h2 class="border-b border-slate-100 px-4 py-3 font-semibold text-slate-900">Demandes de congé <span class="ml-1 rounded-full bg-amber-100 px-2 text-xs text-amber-800" x-text="congesEnAttente.length"></span></h2>
            <div class="max-h-80 divide-y divide-slate-100 overflow-y-auto">
                <template x-for="c in congesEnAttente" :key="c.id">
                    <div class="flex flex-wrap items-center gap-3 px-4 py-2.5">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium" x-text="c.employe + ' — ' + c.type"></p>
                            <p class="text-xs text-slate-500" x-text="'Du ' + c.date_debut.split('-').reverse().join('/') + ' au ' + c.date_fin.split('-').reverse().join('/') + (c.motif ? ' · ' + c.motif : '')"></p>
                        </div>
                        <div class="flex gap-1.5">
                            <x-btn size="sm" variant="success" x-on:click="deciderConge(c, true)">Approuver</x-btn>
                            <x-btn size="sm" variant="secondary" x-on:click="deciderConge(c, false)">Refuser</x-btn>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        {{-- Choix du type de saisie --}}
        <div x-show="!form" class="grid gap-3 sm:grid-cols-2">
            <template x-for="[type, aide, groupe] in actions" :key="type">
                <button type="button" x-on:click="ouvrir(type)" class="rounded-xl border border-slate-200 bg-white p-4 text-left shadow-xs transition hover:border-brand-500 hover:shadow">
                    <span class="block text-[11px] font-semibold tracking-wider text-slate-400 uppercase" x-text="groupe"></span>
                    <span class="block font-semibold text-slate-900" x-text="titres[type]"></span>
                    <span class="mt-0.5 block text-sm text-slate-500" x-text="aide"></span>
                </button>
            </template>
            <p x-show="refs && !actions.length && !depensesAValider.length && !congesEnAttente.length" class="text-sm text-slate-500">Aucune saisie disponible pour votre compte. Les pages que vous consultez restent lisibles hors connexion.</p>
        </div>

        {{-- Formulaire --}}
        <form x-show="form" x-on:submit.prevent="enregistrer()" class="rounded-xl border border-slate-200 bg-white shadow-xs">
            <div class="flex items-center justify-between border-b border-slate-100 px-4 py-3">
                <h2 class="font-semibold text-slate-900"><span x-text="titres[form]"></span> <span x-show="edition" class="text-xs font-normal text-amber-600">(modification)</span></h2>
                <button type="button" x-on:click="fermer()" class="rounded p-1 text-slate-400 hover:bg-slate-100" aria-label="Fermer">✕</button>
            </div>
            <div x-show="brouillonRestaure" class="flex items-center justify-between gap-2 border-b border-amber-100 bg-amber-50 px-4 py-2 text-xs text-amber-800">
                <span>Brouillon restauré (saisie interrompue le <span x-text="fmtDate(brouillonRestaure)"></span>).</span>
                <button type="button" class="font-semibold underline" x-on:click="brouillonRestaure = null">OK</button>
            </div>
            <div class="space-y-4 p-4">
                {{-- Dépense : portée --}}
                <template x-if="form === 'depense' && peut('depenses.interne')">
                    <div class="flex gap-2 text-sm">
                        <label class="flex flex-1 items-center gap-2 rounded-lg border p-2" :class="f.portee === 'chantier' && 'border-brand-500 bg-brand-50'"><input type="radio" value="chantier" x-model="f.portee" x-on:change="f.categorie_id = ''"> Chantier</label>
                        <label class="flex flex-1 items-center gap-2 rounded-lg border p-2" :class="f.portee === 'interne' && 'border-brand-500 bg-brand-50'"><input type="radio" value="interne" x-model="f.portee" x-on:change="f.categorie_id = ''"> Interne (frais généraux)</label>
                    </div>
                </template>

                {{-- Chantier --}}
                <div x-show="afficherChantier">
                    <label class="form-label">Chantier</label>
                    <select x-model="f.chantier_id" x-on:change="form === 'pointage' && preparerPointage(); f.tache_id = ''" class="form-input">
                        <option value="">— Choisir —</option>
                        <template x-for="c in listeChantiers()" :key="c.id">
                            <option :value="c.id" x-text="c.code + ' — ' + c.nom" :selected="String(c.id) === String(f.chantier_id)"></option>
                        </template>
                    </select>
                    <p x-show="erreurs.chantier_id" class="mt-1 text-xs text-red-600" x-text="erreurs.chantier_id"></p>
                </div>

                {{-- ---------- JOURNAL ---------- --}}
                <template x-if="form === 'journal'">
                    <div class="space-y-4">
                        <div class="grid grid-cols-2 gap-3">
                            <div><label class="form-label">Date</label><input type="date" x-model="f.date_rapport" :max="aujourdhui" class="form-input"></div>
                            <div><label class="form-label">Météo</label><input x-model="f.meteo" class="form-input" placeholder="Ensoleillé, pluie…"></div>
                        </div>
                        <div>
                            <div class="mb-1 flex items-center justify-between">
                                <span class="form-label mb-0">Lignes du journal</span>
                                <button type="button" x-on:click="ajouterLigne()" class="text-xs font-medium text-brand-600">+ Ajouter une ligne</button>
                            </div>
                            <div class="space-y-2">
                                <template x-for="(l, i) in f.lignes" :key="i">
                                    <div class="space-y-2 rounded-lg border border-slate-200 p-3">
                                        <div class="flex gap-2">
                                            <select x-model="l.type" class="form-input w-40">
                                                <template x-for="(lib, val) in refs.types_lignes" :key="val"><option :value="val" x-text="lib" :selected="val === l.type"></option></template>
                                            </select>
                                            <input x-model="l.designation" class="form-input flex-1" placeholder="Désignation">
                                            <button type="button" x-on:click="f.lignes.splice(i, 1)" class="px-1 text-slate-400 hover:text-red-600" aria-label="Retirer">✕</button>
                                        </div>
                                        <p x-show="erreurs['ligne' + i]" class="text-xs text-red-600" x-text="erreurs['ligne' + i]"></p>
                                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                            <input type="number" step="any" min="0" x-model="l.quantite" class="form-input" placeholder="Quantité">
                                            <input x-model="l.unite" class="form-input" placeholder="Unité">
                                            <template x-if="l.type === 'travaux'">
                                                <select x-model="l.tache_id" class="form-input">
                                                    <option value="">Tâche (facultatif)</option>
                                                    <template x-for="t in taches" :key="t.id"><option :value="t.id" x-text="t.libelle + ' (' + t.avancement + ' %)'" :selected="t.id == l.tache_id"></option></template>
                                                </select>
                                            </template>
                                            <template x-if="l.type === 'travaux' && l.tache_id">
                                                <input type="number" min="0" max="100" x-model="l.avancement" class="form-input" placeholder="Avancement %">
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                        <div><label class="form-label">Observations</label><textarea x-model="f.observations" rows="2" class="form-input"></textarea></div>
                        <div><label class="form-label">Incidents</label><textarea x-model="f.incidents" rows="2" class="form-input"></textarea></div>
                    </div>
                </template>

                {{-- ---------- POINTAGE ---------- --}}
                <template x-if="form === 'pointage'">
                    <div class="space-y-3">
                        <div class="flex flex-wrap items-end gap-3">
                            <div><label class="form-label">Date</label><input type="date" x-model="f.date" :max="aujourdhui" class="form-input"></div>
                            <button type="button" x-on:click="toutPresent(true)" class="rounded-lg px-2.5 py-2 text-xs ring-1 ring-slate-300">Tous présents</button>
                            <button type="button" x-on:click="toutPresent(false)" class="rounded-lg px-2.5 py-2 text-xs ring-1 ring-slate-300">Tous absents</button>
                        </div>
                        <p x-show="erreurs.pointages" class="text-xs text-red-600" x-text="erreurs.pointages"></p>
                        <div class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                            <template x-for="p in f.pointages" :key="p.employe_id">
                                <div class="flex flex-wrap items-center gap-2 p-2.5" :class="!p.present && 'bg-red-50/60'">
                                    <label class="flex min-w-0 flex-1 items-center gap-3">
                                        <input type="checkbox" x-model="p.present" class="size-5 rounded border-slate-300 text-emerald-600">
                                        <span class="min-w-0">
                                            <span class="block truncate text-sm font-medium" x-text="employe(p.employe_id)?.nom"></span>
                                            <span class="block text-xs text-slate-500" x-text="(employe(p.employe_id)?.matricule || '') + ' · ' + (employe(p.employe_id)?.fonction || '')"></span>
                                        </span>
                                    </label>
                                    <input type="number" step="0.5" min="0" max="12" x-model="p.heures_sup" :disabled="!p.present" class="form-input w-20 py-1" title="Heures sup">
                                    <input x-model="p.observation" class="form-input w-full py-1 sm:w-48" :placeholder="p.present ? 'Observation' : 'Motif de l\'absence'">
                                </div>
                            </template>
                        </div>
                        <p class="text-xs text-slate-500"><span x-text="f.pointages.filter(p => p.present).length"></span> présent(s) / <span x-text="f.pointages.length"></span>. Un pointage déjà saisi pour ce jour sera mis à jour.</p>
                    </div>
                </template>

                {{-- ---------- DÉPENSE ---------- --}}
                <template x-if="form === 'depense'">
                    <div class="space-y-4">
                        <div x-show="f.portee === 'chantier' && taches.length">
                            <label class="form-label">Tâche (facultatif)</label>
                            <select x-model="f.tache_id" class="form-input">
                                <option value="">—</option>
                                <template x-for="t in taches" :key="t.id"><option :value="t.id" x-text="t.libelle" :selected="t.id == f.tache_id"></option></template>
                            </select>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="form-label">Catégorie</label>
                                <select x-model="f.categorie_id" class="form-input">
                                    <option value="">— Choisir —</option>
                                    <template x-for="c in categories" :key="c.id"><option :value="c.id" x-text="c.nom" :selected="c.id == f.categorie_id"></option></template>
                                </select>
                                <p x-show="erreurs.categorie_id" class="mt-1 text-xs text-red-600" x-text="erreurs.categorie_id"></p>
                            </div>
                            <div><label class="form-label">Date</label><input type="date" x-model="f.date_depense" :max="aujourdhui" class="form-input"></div>
                        </div>
                        <div>
                            <label class="form-label">Libellé</label><input x-model="f.libelle" class="form-input" placeholder="Gasoil groupe électrogène…">
                            <p x-show="erreurs.libelle" class="mt-1 text-xs text-red-600" x-text="erreurs.libelle"></p>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="form-label">Montant (F CFA)</label><input type="number" min="1" step="1" inputmode="numeric" x-model="f.montant" class="form-input">
                                <p x-show="erreurs.montant" class="mt-1 text-xs text-red-600" x-text="erreurs.montant"></p>
                            </div>
                            <div>
                                <label class="form-label">Paiement</label>
                                <select x-model="f.mode_paiement" class="form-input">
                                    <template x-for="(lib, val) in refs.modes_paiement" :key="val"><option :value="val" x-text="lib" :selected="val === f.mode_paiement"></option></template>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="form-label">Fournisseur</label>
                                <select x-model="f.fournisseur_id" class="form-input">
                                    <option value="">—</option>
                                    <template x-for="fo in refs.fournisseurs" :key="fo.id"><option :value="fo.id" x-text="fo.nom" :selected="fo.id == f.fournisseur_id"></option></template>
                                </select>
                            </div>
                            <div><label class="form-label">N° de pièce</label><input x-model="f.reference_piece" class="form-input"></div>
                        </div>
                        <div>
                            <label class="form-label">Justificatif (photo ou PDF)</label>
                            <input type="file" accept="image/*,application/pdf" capture="environment" x-on:change="choisirFichier($event)" class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-brand-700">
                            <img x-show="apercu" :src="apercu" class="mt-2 max-h-40 rounded-lg border border-slate-200" alt="Aperçu du justificatif">
                            <p x-show="edition && !fichier" class="mt-1 text-xs text-slate-500">Le justificatif déjà joint est conservé.</p>
                            <p x-show="erreurs.justificatif" class="mt-1 text-xs text-red-600" x-text="erreurs.justificatif"></p>
                        </div>
                    </div>
                </template>

                {{-- ---------- AVANCEMENT ---------- --}}
                <template x-if="form === 'avancement'">
                    <div class="space-y-4">
                        <div>
                            <label class="form-label">Tâche</label>
                            <select x-model="f.tache_id" class="form-input">
                                <option value="">— Choisir —</option>
                                <template x-for="t in taches" :key="t.id"><option :value="t.id" x-text="t.libelle + ' (actuellement ' + t.avancement + ' %)'" :selected="t.id == f.tache_id"></option></template>
                            </select>
                            <p x-show="erreurs.tache_id" class="mt-1 text-xs text-red-600" x-text="erreurs.tache_id"></p>
                        </div>
                        <div>
                            <label class="form-label">Nouvel avancement : <span x-text="(f.avancement || 0) + ' %'"></span></label>
                            <input type="range" min="0" max="100" step="5" x-model.number="f.avancement" class="w-full accent-brand-600">
                            <p x-show="erreurs.avancement" class="mt-1 text-xs text-red-600" x-text="erreurs.avancement"></p>
                            <p class="mt-1 text-xs text-slate-500">Hors-ligne, l'avancement ne peut qu'augmenter : si une valeur plus haute a été saisie entre-temps, elle est conservée.</p>
                        </div>
                    </div>
                </template>

                {{-- ---------- SORTIE DE STOCK ---------- --}}
                <template x-if="form === 'sortie_stock'">
                    <div class="space-y-4">
                        <div>
                            <label class="form-label">Article</label>
                            <select x-model="f.article_id" class="form-input">
                                <option value="">— Choisir —</option>
                                <template x-for="a in refs.articles" :key="a.id"><option :value="a.id" x-text="a.designation + ' (' + Number(a.stock_actuel) + ' ' + a.unite + ')'" :selected="a.id == f.article_id"></option></template>
                            </select>
                            <p x-show="erreurs.article_id" class="mt-1 text-xs text-red-600" x-text="erreurs.article_id"></p>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="form-label">Quantité <span x-text="article(f.article_id)?.unite || ''"></span></label>
                                <input type="number" step="any" min="0" x-model="f.quantite" class="form-input">
                                <p x-show="erreurs.quantite" class="mt-1 text-xs" :class="erreurs.quantite?.startsWith('Stock connu') ? 'text-amber-600' : 'text-red-600'" x-text="erreurs.quantite"></p>
                            </div>
                            <div><label class="form-label">Date</label><input type="date" x-model="f.date_mouvement" :max="aujourdhui" class="form-input"></div>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div><label class="form-label">Référence (bon)</label><input x-model="f.reference" class="form-input"></div>
                            <div><label class="form-label">Observation</label><input x-model="f.observation" class="form-input"></div>
                        </div>
                    </div>
                </template>

                {{-- ---------- ENTRÉE / INVENTAIRE ---------- --}}
                <template x-if="form === 'entree_stock' || form === 'inventaire'">
                    <div class="space-y-4">
                        <div>
                            <label class="form-label">Article</label>
                            <select x-model="f.article_id" class="form-input">
                                <option value="">— Choisir —</option>
                                <template x-for="a in refs.articles" :key="a.id"><option :value="a.id" x-text="a.designation + ' (' + Number(a.stock_actuel) + ' ' + a.unite + ')'" :selected="a.id == f.article_id"></option></template>
                            </select>
                            <p x-show="erreurs.article_id" class="mt-1 text-xs text-red-600" x-text="erreurs.article_id"></p>
                        </div>
                        <template x-if="form === 'inventaire'">
                            <div class="flex gap-2 text-sm">
                                <label class="flex flex-1 items-center gap-2 rounded-lg border p-2" :class="f.sens === 'manquant' && 'border-brand-500 bg-brand-50'"><input type="radio" value="manquant" x-model="f.sens"> Manquant (−)</label>
                                <label class="flex flex-1 items-center gap-2 rounded-lg border p-2" :class="f.sens === 'surplus' && 'border-brand-500 bg-brand-50'"><input type="radio" value="surplus" x-model="f.sens"> Surplus (+)</label>
                            </div>
                        </template>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="form-label">Quantité <span x-text="article(f.article_id)?.unite || ''"></span></label>
                                <input type="number" step="any" min="0" x-model="f.quantite" class="form-input">
                                <p x-show="erreurs.quantite" class="mt-1 text-xs text-red-600" x-text="erreurs.quantite"></p>
                            </div>
                            <div><label class="form-label">Date</label><input type="date" x-model="f.date_mouvement" :max="aujourdhui" class="form-input"></div>
                        </div>
                        <template x-if="form === 'entree_stock'">
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="form-label">Prix unitaire (F)</label>
                                    <input type="number" min="0" step="any" x-model="f.prix_unitaire" class="form-input" :placeholder="article(f.article_id) ? 'Coût moyen : ' + Number(article(f.article_id).cout_moyen) : ''">
                                    <p x-show="erreurs.prix_unitaire" class="mt-1 text-xs text-red-600" x-text="erreurs.prix_unitaire"></p>
                                </div>
                                <div>
                                    <label class="form-label">Fournisseur</label>
                                    <select x-model="f.fournisseur_id" class="form-input">
                                        <option value="">—</option>
                                        <template x-for="fo in refs.fournisseurs" :key="fo.id"><option :value="fo.id" x-text="fo.nom" :selected="fo.id == f.fournisseur_id"></option></template>
                                    </select>
                                </div>
                            </div>
                        </template>
                        <template x-if="form === 'entree_stock'">
                            <label class="flex items-start gap-2 rounded-lg border border-slate-200 p-3 text-sm"><input type="checkbox" x-model="f.creer_achat" class="mt-0.5 size-4 rounded border-slate-300 text-brand-600"> <span>Créer la dépense d'achat (à valider). Décochez si l'achat est déjà saisi dans Dépenses ou s'il n'y a pas d'achat.</span></label>
                        </template>
                        <div class="grid grid-cols-2 gap-3">
                            <div><label class="form-label">Référence (bon)</label><input x-model="f.reference" class="form-input"></div>
                            <div><label class="form-label">Observation</label><input x-model="f.observation" class="form-input"></div>
                        </div>
                    </div>
                </template>

                {{-- ---------- MATÉRIEL ---------- --}}
                <template x-if="['materiel_etat', 'materiel_affectation', 'maintenance'].includes(form)">
                    <div class="space-y-4">
                        <div>
                            <label class="form-label">Matériel / engin</label>
                            <select x-model="f.materiel_id" class="form-input">
                                <option value="">— Choisir —</option>
                                <template x-for="m in refs.materiels" :key="m.id"><option :value="m.id" x-text="m.code + ' — ' + m.designation + ' (' + refs.etats_materiel[m.etat] + (m.chantier ? ', ' + m.chantier : '') + ')'" :selected="m.id == f.materiel_id"></option></template>
                            </select>
                            <p x-show="erreurs.materiel_id" class="mt-1 text-xs text-red-600" x-text="erreurs.materiel_id"></p>
                        </div>
                        <template x-if="form === 'materiel_etat'">
                            <div>
                                <label class="form-label">Nouvel état</label>
                                <select x-model="f.etat" class="form-input">
                                    <template x-for="(lib, val) in refs.etats_materiel" :key="val"><option :value="val" x-text="lib" :selected="val === f.etat"></option></template>
                                </select>
                            </div>
                        </template>
                        <template x-if="form === 'materiel_affectation'">
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="form-label">Chantier</label>
                                    <select x-model="f.chantier_id" class="form-input">
                                        <option value="">Retour au parc</option>
                                        <template x-for="c in refs.chantiers" :key="c.id"><option :value="c.id" x-text="c.code + ' — ' + c.nom" :selected="c.id == f.chantier_id"></option></template>
                                    </select>
                                    <p x-show="erreurs.chantier_id" class="mt-1 text-xs text-red-600" x-text="erreurs.chantier_id"></p>
                                </div>
                                <div><label class="form-label">À partir du</label><input type="date" x-model="f.date_debut" class="form-input"></div>
                            </div>
                        </template>
                        <template x-if="form === 'maintenance'">
                            <div class="space-y-4">
                                <div class="grid grid-cols-2 gap-3">
                                    <div><label class="form-label">Date</label><input type="date" x-model="f.date_maintenance" :max="aujourdhui" class="form-input"></div>
                                    <div>
                                        <label class="form-label">Type</label>
                                        <select x-model="f.type" class="form-input"><option value="corrective">Corrective (réparation)</option><option value="preventive">Préventive (entretien)</option></select>
                                    </div>
                                </div>
                                <div>
                                    <label class="form-label">Description</label><input x-model="f.description" class="form-input" placeholder="Vidange, changement de pneu…">
                                    <p x-show="erreurs.description" class="mt-1 text-xs text-red-600" x-text="erreurs.description"></p>
                                </div>
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <label class="form-label">Coût (F)</label><input type="number" min="0" step="any" x-model="f.cout" class="form-input">
                                        <p x-show="erreurs.cout" class="mt-1 text-xs text-red-600" x-text="erreurs.cout"></p>
                                    </div>
                                    <div>
                                        <label class="form-label">État après</label>
                                        <select x-model="f.etat_apres" class="form-input">
                                            <option value="">Inchangé</option>
                                            <template x-for="(lib, val) in refs.etats_materiel" :key="val"><option :value="val" x-text="lib" :selected="val === f.etat_apres"></option></template>
                                        </select>
                                    </div>
                                </div>
                                <label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" x-model="f.creer_depense" class="rounded border-slate-300"> Enregistrer le coût en dépense</label>
                            </div>
                        </template>
                    </div>
                </template>

                {{-- ---------- RH : CONGÉ / AVANCE ---------- --}}
                <template x-if="form === 'conge' || form === 'avance'">
                    <div class="space-y-4">
                        <div>
                            <label class="form-label">Employé</label>
                            <select x-model="f.employe_id" class="form-input">
                                <option value="">— Choisir —</option>
                                <template x-for="e in refs.employes" :key="e.id"><option :value="e.id" x-text="e.nom + ' (' + e.matricule + ')'" :selected="e.id == f.employe_id"></option></template>
                            </select>
                            <p x-show="erreurs.employe_id" class="mt-1 text-xs text-red-600" x-text="erreurs.employe_id"></p>
                        </div>
                        <template x-if="form === 'conge'">
                            <div class="space-y-4">
                                <div>
                                    <label class="form-label">Type</label>
                                    <select x-model="f.type" class="form-input">
                                        <template x-for="(lib, val) in refs.types_conge" :key="val"><option :value="val" x-text="lib" :selected="val === f.type"></option></template>
                                    </select>
                                </div>
                                <div class="grid grid-cols-2 gap-3">
                                    <div><label class="form-label">Du</label><input type="date" x-model="f.date_debut" class="form-input"></div>
                                    <div>
                                        <label class="form-label">Au</label><input type="date" x-model="f.date_fin" :min="f.date_debut" class="form-input">
                                        <p x-show="erreurs.date_fin" class="mt-1 text-xs text-red-600" x-text="erreurs.date_fin"></p>
                                    </div>
                                </div>
                                <div><label class="form-label">Motif</label><input x-model="f.motif" class="form-input"></div>
                                <label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" x-model="f.approuver" class="rounded border-slate-300"> Approuver directement</label>
                            </div>
                        </template>
                        <template x-if="form === 'avance'">
                            <div class="space-y-4">
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <label class="form-label">Montant (F)</label><input type="number" min="1" step="1" inputmode="numeric" x-model="f.montant" class="form-input">
                                        <p x-show="erreurs.montant" class="mt-1 text-xs text-red-600" x-text="erreurs.montant"></p>
                                    </div>
                                    <div><label class="form-label">Date</label><input type="date" x-model="f.date_avance" :max="aujourdhui" class="form-input"></div>
                                </div>
                                <div class="grid grid-cols-2 gap-3">
                                    <div><label class="form-label">Retenue sur la paie de</label><input type="month" x-model="f.periode_retenue" class="form-input"></div>
                                    <div><label class="form-label">Motif</label><input x-model="f.motif" class="form-input"></div>
                                </div>
                            </div>
                        </template>
                    </div>
                </template>

                <p x-show="erreurs.date" class="text-xs text-red-600" x-text="erreurs.date"></p>
            </div>
            <div class="flex items-center justify-end gap-2 border-t border-slate-100 px-4 py-3">
                <x-btn variant="secondary" x-on:click="fermer()">Annuler</x-btn>
                <x-btn type="submit">Enregistrer</x-btn>
            </div>
        </form>
    </section>

    {{-- ===================== EN ATTENTE ===================== --}}
    <section x-show="!chargement && onglet === 'attente'" class="space-y-3">
        <div class="flex items-center justify-between text-sm">
            <span class="text-slate-600">
                <span x-text="enAttente"></span> en attente d'envoi<span x-show="aCorriger"> · <span class="font-semibold text-red-600" x-text="aCorriger"></span> à corriger</span>
            </span>
            <x-btn size="sm" variant="secondary" x-on:click="synchroniserMaintenant()" ::disabled="!$store.reseau.enLigne || $store.reseau.enCours || !enAttente">
                <span x-text="$store.reseau.enCours ? 'Envoi…' : 'Synchroniser'"></span>
            </x-btn>
        </div>
        <div x-show="!items.length" class="rounded-xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500">Tout est synchronisé.</div>
        <template x-for="item in items" :key="item.uuid">
            <div class="rounded-xl border bg-white p-3 shadow-xs" :class="item.statut === 'en_attente' ? 'border-slate-200' : 'border-red-300'">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <span class="text-xs font-semibold tracking-wide text-slate-500 uppercase" x-text="titres[item.type]"></span>
                        <p class="truncate text-sm font-medium text-slate-900" x-text="item.libelle"></p>
                        <p class="text-xs text-slate-500">Saisi le <span x-text="fmtDate(item.cree_le)"></span><span x-show="item.fichier"> · 📎 justificatif</span></p>
                    </div>
                    <span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium"
                          :class="{ 'bg-brand-50 text-brand-700': item.statut === 'en_attente', 'bg-red-50 text-red-700': item.statut === 'erreur', 'bg-amber-50 text-amber-800': item.statut === 'conflit' }"
                          x-text="{ en_attente: 'En attente', erreur: 'Refusée', conflit: 'Conflit' }[item.statut]"></span>
                </div>
                <p x-show="item.erreur" class="mt-2 rounded-lg bg-red-50 px-2.5 py-1.5 text-xs text-red-700" x-text="item.erreur"></p>
                <div class="mt-2 flex flex-wrap gap-2">
                    <x-btn size="sm" variant="secondary" x-show="!item.type.endsWith('_decision')" x-on:click="modifier(item)">Modifier</x-btn>
                    <x-btn size="sm" variant="secondary" x-show="item.statut === 'erreur'" x-on:click="reessayer(item)">Réessayer</x-btn>
                    <x-btn size="sm" variant="primary" x-show="item.statut === 'conflit'" x-on:click="remplacer(item)">Remplacer le rapport existant</x-btn>
                    <x-btn size="sm" variant="danger-soft" x-on:click="supprimer(item)">Supprimer</x-btn>
                </div>
            </div>
        </template>
    </section>

    {{-- ===================== HISTORIQUE ===================== --}}
    <section x-show="!chargement && onglet === 'historique'" class="space-y-2">
        <div x-show="!historique.length" class="rounded-xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500">Aucune saisie envoyée depuis cet appareil.</div>
        <template x-for="h in historique" :key="h.uuid">
            <div class="flex items-start gap-3 rounded-xl border border-slate-200 bg-white p-3">
                <span class="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-xs text-emerald-700">✓</span>
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium text-slate-900" x-text="h.libelle"></p>
                    <p class="text-xs text-slate-500"><span x-text="h.message"></span> · envoyé le <span x-text="fmtDate(h.synchro_le)"></span></p>
                </div>
            </div>
        </template>
    </section>
</div>
</x-layouts.app>

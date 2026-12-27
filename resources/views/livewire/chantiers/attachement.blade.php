@php
    $nbSites = $sites->count();
    $nbPrec = $precedent ? 1 : 0; // colonnes « précédent » et « période » : à partir du 2e attachement
    $ttc = $devis->ttc($calcul->totalRealise);
    $q3 = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 3, ',', ' '), '0'), ',');
@endphp
<div>
    <x-page-header :title="'Attachement n°'.$attachement->numero" :subtitle="$chantier->nom">
        <x-slot:breadcrumb>
            <a href="{{ route('chantiers.index') }}" wire:navigate class="link">Chantiers</a> /
            <a href="{{ route('chantiers.show', ['chantier' => $chantier, 'onglet' => 'devis']) }}" wire:navigate class="link">{{ $chantier->code }}</a> / Attachements
        </x-slot:breadcrumb>
        <x-slot:actions>
            <x-badge :value="$attachement->statut" class="text-sm" />
            <x-btn variant="secondary" :href="route('pdf.attachement', [$chantier, $attachement])" target="_blank">PDF</x-btn>
            <x-btn variant="secondary" :href="route('export.attachement', [$chantier, $attachement])" title="Classeur avec les formules actives">Excel</x-btn>
            @if ($modifiable)
                <x-btn variant="danger-soft" wire:click="supprimer" wire:confirm="Supprimer ce brouillon d'attachement ?">Supprimer</x-btn>
                <x-btn variant="secondary" wire:click="enregistrer">Enregistrer</x-btn>
                @can('attachements.valider')
                    <x-btn variant="success" wire:click="valider" wire:confirm="Valider l'attachement n°{{ $attachement->numero }} ? Il sera figé et servira de base au décompte.">Valider</x-btn>
                @endcan
            @elseif ($attachement->estValide())
                @if ($decompte)
                    @can('marches.view')<x-btn variant="secondary" :href="route('marches.show', $decompte->marche_id)" wire:navigate>Décompte n°{{ $decompte->numero }}</x-btn>@endcan
                @elseif ($chantier->marche_id)
                    @can('marches.manage')<x-btn wire:click="genererDecompte" wire:confirm="Créer le décompte de {{ fcfa($attachement->montant_periode) }} HT pour cet attachement ?">Générer le décompte</x-btn>@endcan
                @endif
                @can('attachements.valider')
                    <x-btn variant="ghost" wire:click="annulerValidation" wire:confirm="Remettre cet attachement en brouillon pour le corriger ?">Remettre en brouillon</x-btn>
                @endcan
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-5">
        <div class="col-span-2 rounded-xl border border-slate-200 bg-white p-4 shadow-xs lg:col-span-1">
            <p class="text-xs font-semibold tracking-wide text-slate-500 uppercase">Avancement</p>
            <p class="mt-1 text-2xl font-bold text-slate-900">{{ number_format($calcul->avancement(), 1, ',', ' ') }} %</p>
            <x-progress :value="$calcul->avancement()" :label="false" class="mt-2" />
        </div>
        <x-stat label="Montant du devis HT" :value="fcfa($calcul->totalPrevu)" />
        <x-stat label="Réalisé cumulé HT" :value="fcfa($calcul->totalRealise)" accent="brand" :sub="'TTC : '.fcfa($ttc)" />
        <x-stat :label="$precedent ? 'Attachement n°'.$precedent->numero.' (précédent)' : 'Précédent'" :value="$precedent ? fcfa($calcul->totalPrecedent) : '—'" :sub="$precedent ? 'du '.date_fr($precedent->date_attachement) : 'Premier attachement'" />
        <x-stat label="Réalisé sur la période HT" :value="fcfa($calcul->totalPeriode())" accent="green" sub="Cumul − précédent" />
    </div>

    <x-card class="mb-6">
        <div class="grid gap-4 sm:grid-cols-3">
            <x-field label="Date de l'attachement" name="date_attachement" required>
                <input type="date" wire:model="date_attachement" class="form-input" @disabled(! $modifiable)>
            </x-field>
            <x-field label="Contrôleur / bureau de contrôle" name="controleur">
                <input wire:model="controleur" class="form-input" placeholder="Nom du contrôleur présent" @disabled(! $modifiable)>
            </x-field>
            <x-field label="Observations" name="observations">
                <input wire:model="observations" class="form-input" @disabled(! $modifiable)>
            </x-field>
        </div>
        @if ($calcul->depassementsFermes)
            <div class="mt-4 grid items-end gap-3 sm:grid-cols-[1fr_auto]">
                <x-field label="Motif des dépassements de quantités" name="motif_depassement" :hint="$modifiable ? count($calcul->depassementsFermes).' poste(s) dépassent le devis. La validation demande un avenant signé ou un motif.' : null">
                    <input wire:model="motif_depassement" class="form-input" maxlength="500" @disabled(! $modifiable)>
                </x-field>
                @if ($modifiable && $chantier->marche_id)
                    @can('marches.manage')<x-btn variant="secondary" wire:click="preparerAvenant" class="mb-5">Préparer un avenant</x-btn>@endcan
                @endif
            </div>
        @endif
        @if ($attachement->estValide())
            <p class="mt-3 text-xs text-slate-500">Validé le {{ $attachement->valide_le?->format('d/m/Y à H:i') }} par {{ $attachement->validePar?->name ?? '—' }}.</p>
        @elseif ($modifiable)
            <p class="mt-3 text-xs text-slate-500">Saisissez pour chaque poste la <strong>quantité réalisée cumulée depuis le début du chantier</strong> (constat sur le terrain). @unless ($nbSites)Pour un forfait, vous pouvez saisir directement un pourcentage. @endunless Les quantités de l'attachement précédent sont reprises par défaut.@if ($nbSites) Le <strong>cumul est la somme des sites</strong> ; corrigez-le seulement si nécessaire (forfait commun à tous les sites, par exemple) et videz-le pour revenir à la somme.@endif PDF et Excel reprennent la dernière version enregistrée.</p>
        @endif
        @error('statut')<p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
        @if ($errors->hasAny(['quantites.*', 'quantitesSites.*', 'remarques.*']))<p class="mt-2 text-xs font-medium text-red-600">Une quantité saisie est invalide (nombre positif attendu) : corrigez-la avant d'enregistrer.</p>@endif
        @if ($calcul->depassements || $calcul->reculs || $corriges)
            <div class="mt-3 space-y-1 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                @if ($calcul->depassements)<p>⚠ {{ count($calcul->depassements) }} poste(s) dépassent la quantité du devis (ou sont des « PM » réalisés) — surlignés en orange.</p>@endif
                @if ($calcul->reculs)<p>⚠ {{ count($calcul->reculs) }} poste(s) ont une quantité cumulée inférieure à l'attachement précédent — surlignés en rouge.</p>@endif
                @if ($corriges)<p>⚠ {{ count($corriges) }} poste(s) ont un cumul différent de la somme des sites — signalés par « ≠ ».</p>@endif
            </div>
        @endif
    </x-card>

    <x-card :padding="false">
        <div class="max-h-[70vh] overflow-auto">
            <table class="table-base text-sm">
                <thead class="sticky top-0 z-10 bg-white">
                    <tr>
                        <th>N°</th><th class="min-w-48">Désignation</th><th>U</th>
                        <th class="text-right">Qté devis</th><th class="text-right">PU</th>
                        @if ($nbPrec)<th class="text-right">Qté précéd.</th>@endif @foreach ($sites as $s)<th class="max-w-28 text-right" title="Quantité exécutée — {{ $s->nom }}">{{ $s->nom }}</th>@endforeach<th class="text-right">Qté cumulée · %</th>
                        <th class="text-right">Montant cumulé</th>@if ($nbPrec)<th class="text-right">Période</th>@endif<th class="min-w-44">Observation</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($devis->lignes as $l)
                        @php $c = $calcul->ligne($l->id); $pad = 'padding-left: '.(($l->niveau - 1) * 0.75 + 1).'rem'; @endphp
                        @if (! $l->estPoste())
                            <tr wire:key="l{{ $l->id }}" class="bg-slate-50 font-semibold text-slate-800">
                                <td>{{ $l->numero }}</td>
                                <td colspan="{{ 4 + $nbPrec + $nbSites }}" style="{{ $pad }}">{{ $l->designation }}@if ($c['prevu'] > 0)<span class="ml-2 text-xs font-normal text-slate-500">devis {{ fcfa($c['prevu'], false) }}</span>@endif @if ($modifiable && ! $nbSites)<button type="button" wire:click="toutRealise({{ $l->id }})" class="link ml-2 text-xs font-normal" title="Mettre tous les postes de ce chapitre à 100 %">tout à 100 %</button>@endif</td>
                                <td class="text-right text-xs tabular-nums">{{ $c['pct'] !== null ? number_format($c['pct'], 1, ',', ' ').' %' : '' }}</td>
                                <td class="text-right tabular-nums">{{ $c['realise'] > 0 ? fcfa($c['realise'], false) : '' }}</td>
                                @if ($nbPrec)<td class="text-right tabular-nums">{{ $c['realise'] - $c['precedent'] != 0 ? fcfa($c['realise'] - $c['precedent'], false) : '' }}</td>@endif<td></td>
                            </tr>
                        @else
                            @php
                                $depasse = in_array($l->id, $calcul->depassements, true);
                                $recule = in_array($l->id, $calcul->reculs, true);
                                $corrige = in_array($l->id, $corriges, true);
                            @endphp
                            <tr wire:key="l{{ $l->id }}" @class(['bg-red-50' => $recule, 'bg-amber-50' => $depasse && ! $recule])>
                                <td class="whitespace-nowrap text-slate-500">{{ $l->numero }}</td>
                                <td style="{{ $pad }}" title="{{ $l->description }}">{{ \Illuminate\Support\Str::limit($l->designation, 120) }}@if ($l->modifiee_par_avenant)<x-badge color="violet" class="ml-1">Avenant</x-badge>@endif</td>
                                <td>{{ $l->unite }}</td>
                                <td class="text-right tabular-nums">{{ $l->estPm() ? 'PM' : $q3($l->quantite) }}</td>
                                <td class="text-right tabular-nums" title="Montant devis : {{ fcfa($c['prevu'], false) }}">{{ $l->prix_unitaire !== null ? fcfa($l->prix_unitaire, false) : '—' }}</td>
                                @if ($nbPrec)<td class="text-right text-slate-500 tabular-nums">{{ $c['qte_prec'] ? $q3($c['qte_prec']) : '' }}</td>@endif
                                @foreach ($sites as $s)
                                    <td class="text-right tabular-nums">
                                        @if ($modifiable)
                                            <input type="text" inputmode="decimal" wire:model.blur="quantitesSites.{{ $l->id }}.{{ $s->id }}" class="form-input w-20 min-w-20 px-2 py-1 text-right tabular-nums" placeholder="0" aria-label="Quantité exécutée {{ $s->nom }}">
                                        @else
                                            @php $qs = $quantitesSites[$l->id][$s->id] ?? ''; @endphp
                                            {{ (float) $qs ? $q3($qs) : '' }}
                                        @endif
                                    </td>
                                @endforeach
                                <td class="text-right">
                                    @if ($modifiable)
                                        <div class="flex items-center justify-end gap-1">
                                            @if ($corrige)<span class="font-semibold text-amber-700" title="Cumul différent de la somme des sites">≠</span>@endif
                                            <input type="text" inputmode="decimal" wire:model.blur="quantites.{{ $l->id }}" class="form-input w-20 px-2 py-1 text-right tabular-nums" placeholder="0" aria-label="Quantité cumulée">
                                            @if ($nbSites)
                                                <span class="w-14 text-right text-xs text-slate-500 tabular-nums">{{ $l->estPm() ? 'PM' : ($c['pct'] !== null && $c['qte'] ? number_format($c['pct'], 1, ',', ' ').' %' : '') }}</span>
                                            @elseif (! $l->estPm())
                                                <input type="text" inputmode="decimal" value="{{ $c['pct'] !== null && $c['qte'] ? str_replace('.', ',', $c['pct']) : '' }}" wire:change="fixerPourcentage({{ $l->id }}, $event.target.value)" class="form-input w-14 px-1.5 py-1 text-right text-xs tabular-nums" placeholder="%" aria-label="Pourcentage">
                                            @else
                                                <span class="w-14 text-center text-xs text-slate-400">PM</span>
                                            @endif
                                        </div>
                                    @else
                                        @if ($corrige)<span class="font-semibold text-amber-700" title="Cumul différent de la somme des sites">≠</span>@endif
                                        <span class="font-medium tabular-nums">{{ $c['qte'] ? $q3($c['qte']) : '' }}</span>
                                        @if ($c['pct'] !== null && $c['qte'])<span class="ml-1 text-xs text-slate-500 tabular-nums">({{ number_format($c['pct'], 1, ',', ' ') }} %)</span>@endif
                                    @endif
                                </td>
                                <td class="text-right font-medium tabular-nums">{{ $c['realise'] ? fcfa($c['realise'], false) : '' }}</td>
                                @if ($nbPrec)<td class="text-right tabular-nums">{{ $c['realise'] - $c['precedent'] != 0 ? fcfa($c['realise'] - $c['precedent'], false) : '' }}</td>@endif
                                <td>
                                    @if ($modifiable)
                                        <input type="text" wire:model="remarques.{{ $l->id }}" class="form-input px-2 py-1 text-xs" maxlength="1000" aria-label="Observation sur le poste">
                                    @else
                                        <span class="text-xs text-slate-600">{{ $remarques[$l->id] ?? '' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
                <tfoot class="sticky bottom-0 bg-slate-100 text-sm font-semibold">
                    <tr>
                        <td></td><td class="px-4 py-2">Total HT <span class="ml-2 text-xs font-normal text-slate-500">devis {{ fcfa($calcul->totalPrevu, false) }}</span></td><td colspan="{{ 3 + $nbPrec + $nbSites }}"></td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ number_format($calcul->avancement(), 1, ',', ' ') }} %</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ fcfa($calcul->totalRealise, false) }}</td>
                        @if ($nbPrec)<td class="px-4 py-2 text-right tabular-nums">{{ fcfa($calcul->totalPeriode(), false) }}</td>@endif<td></td>
                    </tr>
                    <tr class="font-normal">
                        <td></td><td class="px-4 py-1.5">TVA {{ $devis->tauxTvaTexte() }} % <span class="ml-2 text-xs text-slate-500">devis {{ fcfa($devis->tva($calcul->totalPrevu), false) }}</span></td><td colspan="{{ 4 + $nbPrec + $nbSites }}"></td>
                        <td class="px-4 py-1.5 text-right tabular-nums">{{ fcfa($devis->tva($calcul->totalRealise), false) }}</td><td colspan="{{ 1 + $nbPrec }}"></td>
                    </tr>
                    <tr>
                        <td></td><td class="px-4 py-1.5">Total TTC <span class="ml-2 text-xs font-normal text-slate-500">devis {{ fcfa($devis->ttc($calcul->totalPrevu), false) }}</span></td><td colspan="{{ 4 + $nbPrec + $nbSites }}"></td>
                        <td class="px-4 py-1.5 text-right tabular-nums">{{ fcfa($ttc, false) }}</td><td colspan="{{ 1 + $nbPrec }}"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="border-t border-slate-100 px-5 py-3 text-sm text-slate-700">Montant de l'attachement arrêté à la somme de : <strong>{{ \App\Support\MontantEnLettres::fcfa($ttc) }} TTC</strong></p>
    </x-card>
    @if ($modifiable)
        <div class="mt-4 flex justify-end gap-2">
            <x-btn variant="secondary" wire:click="enregistrer">Enregistrer</x-btn>
            @can('attachements.valider')
                <x-btn variant="success" wire:click="valider" wire:confirm="Valider l'attachement n°{{ $attachement->numero }} ? Il sera figé et servira de base au décompte.">Valider</x-btn>
            @endcan
        </div>
    @endif
</div>

@php $q3 = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', ' '), '0'), ','); $signe = fn ($v) => ($v > 0 ? '+ ' : '').fcfa($v); @endphp
<div>
    <x-page-header :title="'Avenant n°'.$avenant->numero" :subtitle="$marche->intitule">
        <x-slot:breadcrumb><a href="{{ route('marches.index') }}" wire:navigate class="link">Marchés</a> / <a href="{{ route('marches.show', $marche) }}" wire:navigate class="link">{{ $marche->reference }}</a> / Avenants</x-slot:breadcrumb>
        <x-slot:actions>
            <x-badge :value="$avenant->statut" class="text-sm" />
            @if ($modifiable)
                <x-btn variant="danger-soft" wire:click="supprimer" wire:confirm="Supprimer cet avenant ?">Supprimer</x-btn>
                <x-btn variant="secondary" wire:click="enregistrer">Enregistrer</x-btn>
                <x-btn variant="success" wire:click="signer" wire:confirm="L'avenant est-il signé par le maître d'ouvrage ? Il modifiera le montant du marché et les quantités des devis.">Marquer comme signé</x-btn>
            @elseif ($avenant->estSigne())
                @can('marches.manage')<x-btn variant="ghost" wire:click="annulerSignature" wire:confirm="Remettre cet avenant en brouillon ?">Remettre en brouillon</x-btn>@endcan
            @endif
        </x-slot:actions>
    </x-page-header>

    @php $apres = $m->montant_total_ht + ($avenant->estSigne() ? 0 : (float) $avenant->montant_ht); @endphp
    <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <x-stat label="Marché initial HT" :value="fcfa($m->montant_ht)" />
        <x-stat label="Cet avenant HT" :value="$signe((float) $avenant->montant_ht)" accent="brand" :sub="(float) $m->montant_ht > 0 ? number_format((float) $avenant->montant_ht / (float) $m->montant_ht * 100, 1, ',', ' ').' % du marché initial' : null" />
        <x-stat :label="$avenant->estSigne() ? 'Marché, avenants compris' : 'Marché après signature'" :value="fcfa($apres)" accent="green" />
        <x-stat label="Fin prévue révisée" :value="date_fr($m->date_fin_revisee)" accent="amber" :sub="$avenant->delai_jours ? ($avenant->delai_jours > 0 ? '+ ' : '').$avenant->delai_jours.' jours par cet avenant' : null" />
    </div>

    <x-card class="mb-6">
        <div class="grid gap-4 sm:grid-cols-4">
            <x-field label="Date" name="date_avenant" required><input type="date" wire:model="date_avenant" class="form-input" @disabled(! $modifiable)></x-field>
            <x-field label="Objet" name="objet" required class="sm:col-span-3"><input wire:model="objet" class="form-input" maxlength="255" @disabled(! $modifiable)></x-field>
            <x-field label="Délai (jours, + ou −)" name="delai_jours"><input type="number" wire:model="delai_jours" class="form-input" @disabled(! $modifiable)></x-field>
            <x-field label="Montant HT" name="montant_ht" :hint="$lignes->isEmpty() ? 'Forfait, si l\'avenant ne porte pas sur un devis.' : 'Calculé depuis les lignes.'"><input type="number" step="any" wire:model="montant_ht" class="form-input" @disabled(! $modifiable || $lignes->isNotEmpty())></x-field>
        </div>
        @if ($avenant->estSigne())<p class="mt-3 text-xs text-slate-500">Signé le {{ $avenant->signe_le?->format('d/m/Y à H:i') }}.</p>@endif
    </x-card>

    <x-card title="Lignes de l'avenant" :padding="false">
        <div class="overflow-x-auto">
            <table class="table-base text-sm">
                <thead><tr><th>Chantier</th><th>N°</th><th>Désignation</th><th>U</th><th class="text-right">Quantité</th><th class="text-right">PU</th><th class="text-right">Montant HT</th><th></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($lignes as $l)
                        <tr wire:key="al{{ $l->id }}">
                            <td class="whitespace-nowrap">{{ $l->devis->chantier->code }}</td><td>{{ $l->numero }}</td>
                            <td>{{ $l->designation }} @if ($l->prix_nouveau)<x-badge color="violet">Prix nouveau</x-badge>@endif</td><td>{{ $l->unite }}</td>
                            <td class="text-right tabular-nums">{{ (float) $l->quantite > 0 ? '+ ' : '' }}{{ $q3($l->quantite) }}</td>
                            <td class="text-right tabular-nums">{{ fcfa($l->prix_unitaire, false) }}</td><td class="text-right font-medium tabular-nums">{{ fcfa($l->montant, false) }}</td>
                            <td class="text-right">@if ($modifiable)<x-btn size="sm" variant="danger-soft" wire:click="supprimerLigne({{ $l->id }})" aria-label="Retirer la ligne">×</x-btn>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="8"><x-empty message="Aucune ligne." /></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($modifiable && $listeDevis->isNotEmpty())
            <form wire:submit="ajouterLigne" class="grid gap-3 border-t border-slate-100 p-5 sm:grid-cols-6">
                <x-field label="Devis" name="ligne.devis_id" class="sm:col-span-2"><select wire:model.live="ligne.devis_id" class="form-input">@foreach ($listeDevis as $d)<option value="{{ $d->id }}">{{ $d->chantier->code }} — {{ $d->chantier->nom }}</option>@endforeach</select></x-field>
                <x-field label="Type" name="ligne.type" class="sm:col-span-2"><select wire:model.live="ligne.type" class="form-input"><option value="quantite">Quantité d'un poste existant</option><option value="nouveau">Prix nouveau</option></select></x-field>
                @if (($ligne['type'] ?? '') === 'nouveau')
                    <x-field label="Chapitre" name="ligne.parent_id" class="sm:col-span-2"><select wire:model="ligne.parent_id" class="form-input"><option value="">— Fin du devis —</option>@foreach ($titres as $t)<option value="{{ $t->id }}">{{ $t->numero }} {{ \Illuminate\Support\Str::limit($t->designation, 60) }}</option>@endforeach</select></x-field>
                    <x-field label="N°" name="ligne.numero"><input wire:model="ligne.numero" class="form-input" placeholder="PN 1"></x-field>
                    <x-field label="Désignation" name="ligne.designation" class="sm:col-span-2"><input wire:model="ligne.designation" class="form-input"></x-field>
                    <x-field label="Unité" name="ligne.unite"><input wire:model="ligne.unite" class="form-input"></x-field>
                    <x-field label="Quantité" name="ligne.quantite"><input inputmode="decimal" wire:model="ligne.quantite" class="form-input text-right"></x-field>
                    <x-field label="Prix unitaire" name="ligne.prix_unitaire"><input inputmode="decimal" wire:model="ligne.prix_unitaire" class="form-input text-right"></x-field>
                @else
                    <x-field label="Quantité ajoutée (− pour retirer)" name="ligne.quantite" class="sm:col-span-2"><input inputmode="decimal" wire:model="ligne.quantite" class="form-input text-right"></x-field>
                    <x-field label="Poste" name="ligne.devis_ligne_id" class="sm:col-span-6"><select wire:model="ligne.devis_ligne_id" class="form-input"><option value="">— Choisir —</option>@foreach ($postes as $p)<option value="{{ $p->id }}">{{ $p->numero }} {{ \Illuminate\Support\Str::limit($p->designation, 90) }} ({{ $p->quantite === null ? 'PM' : $q3($p->quantite) }} {{ $p->unite }} à {{ fcfa($p->prix_unitaire, false) }})</option>@endforeach</select></x-field>
                @endif
                <div class="flex justify-end sm:col-span-6"><x-btn type="submit" variant="secondary">Ajouter la ligne</x-btn></div>
            </form>
        @endif
    </x-card>
</div>

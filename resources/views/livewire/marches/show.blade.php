<div>
    <x-page-header :title="$marche->intitule">
        <x-slot:breadcrumb><a href="{{ route('marches.index') }}" wire:navigate class="link">Marchés</a> / {{ $marche->reference }}</x-slot:breadcrumb>
        <x-slot:actions>
            <x-badge :value="$marche->statut" class="text-sm" />
            @can('marches.manage')<x-btn variant="secondary" wire:click="modifier({{ $marche->id }})">Modifier</x-btn>@endcan
        </x-slot:actions>
    </x-page-header>

    <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-5">
        <x-stat label="Montant HT" :value="fcfa($marche->montant_total_ht)" :sub="'TTC : '.fcfa($marche->montant_ttc).($marche->montant_avenants != 0 ? ' · dont avenants : '.fcfa($marche->montant_avenants) : '')" />
        <x-stat label="Facturé (HT)" :value="fcfa($marche->montant_facture)" :sub="$marche->taux_facturation.' % du marché'" accent="blue" />
        <x-stat label="Encaissé" :value="fcfa($marche->montant_encaisse)" :sub="'Reste à encaisser : '.fcfa($marche->decomptes->sum(fn ($d) => $d->setRelation('marche', $marche)->reste_a_encaisser))" accent="green" />
        <x-stat label="Reste à réaliser" :value="fcfa($marche->reste_a_realiser)" accent="amber" />
        <x-stat label="Coût engagé chantiers" :value="fcfa($marche->chantiers->sum(fn ($c) => $c->coutTotal()))" sub="Dépenses + matériaux" accent="brand" />
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
        <x-card title="Informations" class="lg:col-span-1">
            <dl class="space-y-2.5 text-sm">
                @foreach ([
                    'Référence' => $marche->reference,
                    'Client' => $marche->client->nom,
                    'Domaine' => $marche->domaine->label(),
                    'Localisation' => $marche->localisation ?: '—',
                    'TVA' => $marche->taux_tva.' %',
                    'Retenue de garantie' => $marche->taux_retenue_garantie.' %',
                    'Avance de démarrage' => fcfa($marche->avance_demarrage),
                    'Soumission' => date_fr($marche->date_soumission),
                    'Signature' => date_fr($marche->date_signature),
                    'Ordre de service' => date_fr($marche->date_ordre_service),
                    'Délai' => $marche->delai_jours ? $marche->delai_jours.' jours' : '—',
                    'Fin prévue' => date_fr($marche->date_fin_revisee).($marche->date_fin_revisee && ! $marche->date_fin_revisee->equalTo($marche->date_fin_prevue) ? ' (initiale : '.date_fr($marche->date_fin_prevue).')' : ''),
                    'Réception' => date_fr($marche->date_reception),
                ] as $k => $v)
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">{{ $k }}</dt><dd class="text-right font-medium text-slate-800">{{ $v }}</dd></div>
                @endforeach
            </dl>
            @if ($marche->description)<p class="mt-4 border-t border-slate-100 pt-3 text-sm text-slate-600">{{ $marche->description }}</p>@endif
        </x-card>

        <div class="space-y-6 lg:col-span-2">
            @if ($aFacturer->isNotEmpty())
                <x-card title="Attachements validés à facturer" :padding="false">
                    <div class="overflow-x-auto">
                        <table class="table-base">
                            <thead><tr><th>Attachement</th><th>Date</th><th class="text-right">Montant de la période HT</th><th></th></tr></thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($aFacturer as $a)
                                    <tr wire:key="af{{ $a->id }}">
                                        <td>N° {{ $a->numero }}<div class="text-xs text-slate-500">{{ $a->chantier->nom }}</div></td><td>{{ date_fr($a->date_attachement) }}</td>
                                        <td class="text-right font-medium tabular-nums">{{ fcfa($a->montant_periode, false) }}</td>
                                        <td class="text-right">@can('marches.manage')<x-btn size="sm" wire:click="genererDecompte({{ $a->id }})" wire:confirm="Créer le décompte de {{ fcfa($a->montant_periode) }} HT ?">Générer le décompte</x-btn>@endcan</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="border-t border-slate-100 px-5 py-2 text-xs text-slate-500">Déjà facturé avant cette mise à jour ? Ouvrez l'ancien décompte (« Modifier ») et choisissez son attachement.</p>
                </x-card>
            @endif

            <x-card title="Décomptes et encaissements" :padding="false">
                <x-slot:actions>@can('marches.manage')<x-btn size="sm" wire:click="nouveauDecompte">+ Décompte</x-btn>@endcan</x-slot:actions>
                <div class="overflow-x-auto">
                    <table class="table-base">
                        <thead><tr><th>N°</th><th>Date</th><th class="text-right">Montant HT</th><th class="text-right">Net à payer</th><th class="text-right">Encaissé</th><th class="text-right">Reste</th><th>Statut</th><th></th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($marche->decomptes as $d)
                                <tr wire:key="d{{ $d->id }}">
                                    <td>Décompte n° {{ $d->numero }}@if ($d->attachement)<div class="text-xs text-slate-500">Attachement n°{{ $d->attachement->numero }} · {{ $d->attachement->chantier->code }}</div>@endif</td>
                                    <td>{{ date_fr($d->date_decompte) }}</td>
                                    <td class="text-right tabular-nums">{{ fcfa($d->montant_ht, false) }}</td>
                                    <td class="text-right tabular-nums">{{ fcfa($d->net_du, false) }}</td>
                                    <td class="text-right tabular-nums">{{ fcfa($d->montant_paye, false) }}</td>
                                    <td class="text-right font-medium tabular-nums">{{ fcfa($d->reste_a_encaisser, false) }}</td>
                                    <td><x-badge :value="$d->statut" /></td>
                                    <td class="text-right whitespace-nowrap">
                                        <x-btn size="sm" variant="secondary" wire:click="ouvrirEncaissements({{ $d->id }})">Encaissements ({{ $d->encaissements->count() }})</x-btn>
                                        @can('marches.manage')
                                            <x-btn size="sm" variant="ghost" wire:click="modifierDecompte({{ $d->id }})">Modifier</x-btn>
                                            <x-btn size="sm" variant="danger-soft" wire:click="supprimerDecompte({{ $d->id }})" wire:confirm="Supprimer ce décompte ?">×</x-btn>
                                        @endcan
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="8"><x-empty message="Aucun décompte." /></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-card>

            <x-card title="Avenants" :padding="false">
                <x-slot:actions>@can('marches.manage')<x-btn size="sm" variant="secondary" wire:click="creerAvenant">+ Avenant</x-btn>@endcan</x-slot:actions>
                <div class="overflow-x-auto">
                    <table class="table-base">
                        <thead><tr><th>N°</th><th>Date</th><th>Objet</th><th class="text-right">Montant HT</th><th class="text-right">Délai</th><th>Statut</th><th></th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($marche->avenants as $av)
                                <tr wire:key="av{{ $av->id }}">
                                    <td>{{ $av->numero }}</td><td>{{ date_fr($av->date_avenant) }}</td><td>{{ $av->objet ?? '—' }}</td>
                                    <td class="text-right tabular-nums">{{ fcfa($av->montant_ht, false) }}</td><td class="text-right whitespace-nowrap">{{ $av->delai_jours ? $av->delai_jours.' j' : '—' }}</td>
                                    <td><x-badge :value="$av->statut" /></td><td class="text-right"><a href="{{ route('marches.avenant', [$marche, $av]) }}" wire:navigate class="link text-xs">Ouvrir</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="7"><x-empty message="Aucun avenant." /></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-card>

            <x-card title="Chantiers du marché" :padding="false">
                <x-slot:actions>@can('chantiers.manage')<x-btn size="sm" variant="secondary" :href="route('chantiers.index', ['nouveau' => $marche->id])" wire:navigate>+ Chantier</x-btn>@endcan</x-slot:actions>
                <div class="overflow-x-auto">
                    <table class="table-base">
                        <thead><tr><th>Chantier</th><th>Chef</th><th class="w-40">Avancement</th><th class="text-right">Budget</th><th class="text-right">Coût engagé</th><th>Statut</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($marche->chantiers as $c)
                                <tr>
                                    <td><a href="{{ route('chantiers.show', $c) }}" wire:navigate class="link">{{ $c->nom }}</a><div class="text-xs text-slate-500">{{ $c->code }}</div></td>
                                    <td>{{ $c->chef?->name ?? '—' }}</td>
                                    <td><x-progress :value="$c->avancement" /></td>
                                    <td class="text-right tabular-nums">{{ fcfa($c->budget, false) }}</td>
                                    <td class="text-right tabular-nums">{{ fcfa($c->coutTotal(), false) }}</td>
                                    <td><x-badge :value="$c->statut" /></td>
                                </tr>
                            @empty
                                <tr><td colspan="6"><x-empty message="Aucun chantier rattaché." /></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-card>
        </div>
    </div>

    @include('livewire.marches.form-modal')

    <x-modal wire:model="modalDecompte" :title="$decompteId ? 'Modifier le décompte' : 'Nouveau décompte'">
        <form wire:submit="enregistrerDecompte" id="form-decompte" class="grid gap-4 sm:grid-cols-2">
            <x-field label="Numéro" name="decompte.numero" required><input type="number" wire:model="decompte.numero" class="form-input"></x-field>
            <x-field label="Date du décompte" name="decompte.date_decompte" required><input type="date" wire:model="decompte.date_decompte" class="form-input"></x-field>
            <x-field label="Attachement facturé" name="decompte.attachement_id" class="sm:col-span-2">
                <select wire:model.live="decompte.attachement_id" class="form-input"><option value="">— Aucun —</option>
                    @if (($lie = $marche->decomptes->firstWhere('id', $decompteId)?->attachement) && ! $aFacturer->contains('id', $lie->id))<option value="{{ $lie->id }}">N° {{ $lie->numero }} — {{ $lie->chantier->nom }} ({{ fcfa($lie->montant_periode) }})</option>@endif
                    @foreach ($aFacturer as $a)<option value="{{ $a->id }}">N° {{ $a->numero }} — {{ $a->chantier->nom }} ({{ fcfa($a->montant_periode) }})</option>@endforeach
                </select>
            </x-field>
            <x-field label="Montant HT" name="decompte.montant_ht" required><input type="number" step="any" wire:model.blur="decompte.montant_ht" class="form-input"></x-field>
            <x-field label="Statut" name="decompte.statut"><select wire:model="decompte.statut" class="form-input">@foreach (\App\Enums\StatutDecompte::options() as $k => $v)@if (! in_array($k, ['paye', 'partiel']) || $k === ($decompte['statut'] ?? ''))<option value="{{ $k }}">{{ $v }}</option>@endif @endforeach</select></x-field>
            <x-field label="Net à payer (TTC, retenues déduites)" name="decompte.net_a_payer" required hint="Proposé : HT + TVA − retenue de garantie. Déduisez aussi le remboursement de l'avance s'il y en a un."><input type="number" step="any" wire:model="decompte.net_a_payer" class="form-input"></x-field>
            <x-field label="Observations" name="decompte.observations"><input wire:model="decompte.observations" class="form-input"></x-field>
        </form>
        <x-slot:footer>
            <x-btn variant="secondary" x-on:click="show = false">Annuler</x-btn>
            <x-btn type="submit" form="form-decompte">Enregistrer</x-btn>
        </x-slot:footer>
    </x-modal>

    <x-modal wire:model="modalEncaissements" :title="'Encaissements — décompte n° '.($decompteOuvert?->numero ?? '')">
        @if ($decompteOuvert)
            <dl class="mb-4 grid grid-cols-3 gap-3 text-sm">
                <div><dt class="text-slate-500">Net à payer</dt><dd class="font-semibold tabular-nums">{{ fcfa($decompteOuvert->net_du) }}</dd></div>
                <div><dt class="text-slate-500">Encaissé</dt><dd class="font-semibold tabular-nums">{{ fcfa($decompteOuvert->montant_paye) }}</dd></div>
                <div><dt class="text-slate-500">Reste</dt><dd class="font-semibold tabular-nums">{{ fcfa($decompteOuvert->reste_a_encaisser) }}</dd></div>
            </dl>
            <table class="table-base mb-4">
                <thead><tr><th>Date</th><th class="text-right">Montant</th><th>Mode</th><th>Référence</th><th></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($decompteOuvert->encaissements as $enc)
                        <tr wire:key="enc{{ $enc->id }}">
                            <td>{{ date_fr($enc->date_encaissement) }}</td><td class="text-right tabular-nums">{{ fcfa($enc->montant, false) }}</td>
                            <td>{{ $enc->mode_paiement?->label() ?? '—' }}</td><td>{{ $enc->reference ?? '—' }}</td>
                            <td class="text-right">@can('marches.manage')<x-btn size="sm" variant="danger-soft" wire:click="annulerEncaissement({{ $enc->id }})" wire:confirm="Annuler cet encaissement de {{ fcfa($enc->montant) }} ?">Annuler</x-btn>@endcan</td>
                        </tr>
                    @empty
                        <tr><td colspan="5"><x-empty message="Aucun encaissement." /></td></tr>
                    @endforelse
                </tbody>
            </table>
            @can('marches.manage')
                @if ($decompteOuvert->reste_a_encaisser > 0)
                    <form wire:submit="encaisser" id="form-encaissement" class="grid gap-4 sm:grid-cols-2">
                        <x-field label="Date" name="encaissement.date_encaissement" required><input type="date" wire:model="encaissement.date_encaissement" class="form-input"></x-field>
                        <x-field label="Montant reçu" name="encaissement.montant" required><input type="number" step="any" wire:model="encaissement.montant" class="form-input"></x-field>
                        <x-field label="Mode" name="encaissement.mode_paiement"><select wire:model="encaissement.mode_paiement" class="form-input">@foreach (\App\Enums\ModePaiement::options() as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></x-field>
                        <x-field label="Référence" name="encaissement.reference"><input wire:model="encaissement.reference" class="form-input" placeholder="N° de virement, de chèque…"></x-field>
                    </form>
                @endif
            @endcan
        @endif
        <x-slot:footer>
            <x-btn variant="secondary" x-on:click="show = false">Fermer</x-btn>
            @can('marches.manage')@if ($decompteOuvert && $decompteOuvert->reste_a_encaisser > 0)<x-btn type="submit" form="form-encaissement">Enregistrer l'encaissement</x-btn>@endif @endcan
        </x-slot:footer>
    </x-modal>
</div>

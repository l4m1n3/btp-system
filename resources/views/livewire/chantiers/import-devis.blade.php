<div>
    <x-page-header title="Importer le devis" :subtitle="$chantier->nom">
        <x-slot:breadcrumb>
            <a href="{{ route('chantiers.index') }}" wire:navigate class="link">Chantiers</a> /
            <a href="{{ route('chantiers.show', ['chantier' => $chantier, 'onglet' => 'devis']) }}" wire:navigate class="link">{{ $chantier->code }}</a> / Devis
        </x-slot:breadcrumb>
    </x-page-header>

    @if ($verrouille)
        <x-card>
            <p class="text-sm text-slate-700">Ce chantier a déjà des attachements : son devis ne peut plus être remplacé par un import.</p>
            <x-btn variant="secondary" class="mt-3" :href="route('chantiers.show', ['chantier' => $chantier, 'onglet' => 'devis'])" wire:navigate>Retour au devis</x-btn>
        </x-card>
    @else
        {{-- Modèle structuré à remplir avant l'import --}}
        <div class="mb-6 flex flex-col gap-4 rounded-xl border border-brand-100 bg-brand-50 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-start gap-3">
                <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-brand-600 text-xs font-bold text-white">XLSX</span>
                <div>
                    <p class="font-semibold text-slate-900">Pas encore de devis au bon format ?</p>
                    <p class="mt-0.5 text-sm text-slate-600">Téléchargez le modèle structuré (chapitres, postes, unités, PM, montants calculés, mode d'emploi), remplissez-le dans Excel, puis déposez-le ci-dessous. Il est reconnu sans retouche.</p>
                </div>
            </div>
            <x-btn :href="route('chantiers.devis.modele', $chantier)" class="shrink-0">
                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3"/></svg>
                Télécharger le modèle de devis
            </x-btn>
        </div>

        <x-card title="1. Fichier Excel du devis" class="mb-6">
            <div class="grid gap-4 lg:grid-cols-2">
                <x-field name="fichier" hint="Devis quantitatif et estimatif (DQE) au format .xlsx ou .xls. Les onglets « bordereau des prix », « sous-détails » ou « récapitulatif » sont ignorés.">
                    <input type="file" wire:model="fichier" accept=".xlsx,.xlsm,.xls" class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-medium hover:file:bg-slate-200">
                    <div wire:loading wire:target="fichier" class="mt-2 text-xs text-slate-500">Lecture du fichier…</div>
                </x-field>
                <div class="rounded-lg bg-slate-50 p-3 text-xs text-slate-600">
                    <p class="font-semibold text-slate-700">Ce qui est repris</p>
                    <p class="mt-1">N°, désignation, unité, quantité et prix unitaire de chaque poste, avec les chapitres. Les sous-totaux, la TVA et le TTC sont recalculés par l'application ; les totaux du fichier servent seulement de contrôle.</p>
                    <p class="mt-1">Les quantités « PM » sont reprises à 0 (payées seulement si elles sont réalisées).</p>
                </div>
            </div>
            @if ($nomFichier)<p class="mt-3 text-sm text-slate-600">Fichier analysé : <span class="font-medium">{{ $nomFichier }}</span></p>@endif
        </x-card>

        @if ($blocsListe->isNotEmpty())
            <x-card :title="'2. Devis trouvés dans le fichier ('.$blocsListe->count().')'" :padding="false" class="mb-6">
                <div class="overflow-x-auto">
                    <table class="table-base">
                        <thead><tr><th class="w-10"></th><th>Devis</th><th class="text-right">Postes</th><th class="text-right">Total HT recalculé</th><th class="text-right">Total HT du fichier</th><th class="w-28" title="Nombre d'ouvrages identiques (ex. devis d'une borne fontaine, à réaliser 2 fois)">Nb ouvrages</th><th></th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($blocsListe as $b)
                                <tr wire:key="b{{ $b['cle'] }}" @class(['bg-brand-50/40' => $apercu === $b['cle']])>
                                    <td><input type="checkbox" wire:model.live="choix.{{ $b['cle'] }}.ok" class="size-4 rounded border-slate-300 text-brand-600"></td>
                                    <td>
                                        <p class="font-medium text-slate-900">{{ $b['titre'] }}</p>
                                        <p class="text-xs text-slate-500">Onglet « {{ $b['feuille'] }} », ligne {{ $b['ligne_entete'] }}@if ($b['a_quantites_realisees']) · <span class="text-emerald-700">contient des quantités réalisées</span>@endif @if ($b['sites'] ?? []) · {{ count($b['sites']) > 1 ? 'sites' : 'site' }} : {{ implode(', ', $b['sites']) }}@endif</p>
                                        @foreach ($b['avertissements'] as $a)<p class="mt-0.5 text-xs text-amber-700">⚠ {{ $a }}</p>@endforeach
                                    </td>
                                    <td class="text-right tabular-nums">{{ $b['nb_postes'] }}</td>
                                    <td class="text-right font-medium tabular-nums">{{ fcfa($b['total_calcule'], false) }}</td>
                                    <td class="text-right tabular-nums @if ($b['total_fichier'] !== null && abs($b['total_fichier'] - $b['total_calcule']) > 1) text-amber-700 @else text-slate-500 @endif">{{ $b['total_fichier'] !== null ? fcfa($b['total_fichier'], false) : '—' }}</td>
                                    <td><input type="number" min="1" wire:model.live.debounce.500ms="choix.{{ $b['cle'] }}.coef" class="form-input py-1 text-right"></td>
                                    <td class="text-right"><x-btn size="sm" variant="ghost" wire:click="voir('{{ $b['cle'] }}')">Aperçu</x-btn></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-5 py-3">
                    <div class="text-sm text-slate-600">
                        Sélection : <span class="font-semibold text-slate-900">{{ fcfa($totalSelection) }} HT</span>
                        @if ($selectionRealisee)
                            <label class="ml-4 inline-flex items-center gap-2"><input type="checkbox" wire:model="creerAttachement" class="size-4 rounded border-slate-300 text-brand-600"> Créer l'attachement n°1 (brouillon) avec les quantités réalisées du fichier</label>
                        @endif
                        @error('selection')<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                        @error('choix.*')<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <x-btn wire:click="importer" wire:loading.attr="disabled" :wire:confirm="$devisExistant ? 'Le devis actuel du chantier sera remplacé. Continuer ?' : null">Importer comme devis du chantier</x-btn>
                </div>
                <p class="border-t border-slate-100 px-5 py-2 text-xs text-slate-500">Si vous cochez plusieurs devis (par exemple plusieurs ouvrages d'un même site), chacun devient un chapitre du devis du chantier. Pour un fichier qui regroupe plusieurs sites, importez sur chaque chantier le devis de son site.</p>
            </x-card>

            @if ($blocApercu)
                <x-card :title="'Aperçu — '.\Illuminate\Support\Str::limit($blocApercu['titre'], 90)" :padding="false">
                    <div class="max-h-[32rem] overflow-auto">
                        <table class="table-base">
                            <thead class="sticky top-0 bg-white"><tr><th>N°</th><th>Désignation</th><th>Unité</th><th class="text-right">Qté</th><th class="text-right">PU</th><th class="text-right">Montant</th>@if ($blocApercu['a_quantites_realisees'])<th class="text-right">Qté réalisée</th>@endif</tr></thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($blocApercu['lignes'] as $l)
                                    @if ($l['type'] === 'titre')
                                        <tr class="bg-slate-50"><td class="font-semibold">{{ $l['numero'] }}</td><td colspan="{{ $blocApercu['a_quantites_realisees'] ? 6 : 5 }}" class="font-semibold text-slate-800" style="padding-left: {{ ($l['niveau'] - 1) * 0.75 + 1 }}rem">{{ $l['designation'] }}</td></tr>
                                    @else
                                        @php $m = (float) $l['quantite'] * (float) $l['prix_unitaire']; @endphp
                                        <tr>
                                            <td class="whitespace-nowrap text-slate-500">{{ $l['numero'] }}</td>
                                            <td style="padding-left: {{ ($l['niveau'] - 1) * 0.75 + 1 }}rem">{{ \Illuminate\Support\Str::limit($l['designation'], 140) }}@if ($l['description'])<div class="text-xs text-slate-500">{{ \Illuminate\Support\Str::limit($l['description'], 160) }}</div>@endif</td>
                                            <td>{{ $l['unite'] }}</td>
                                            <td class="text-right tabular-nums">{{ $l['quantite'] === null ? 'PM' : rtrim(rtrim(number_format($l['quantite'], 3, ',', ' '), '0'), ',') }}</td>
                                            <td class="text-right tabular-nums">{{ $l['prix_unitaire'] !== null ? fcfa($l['prix_unitaire'], false) : '—' }}</td>
                                            <td class="text-right tabular-nums @if ($l['montant_fichier'] !== null && abs($l['montant_fichier'] - $m) > 1) text-amber-700 @endif" @if ($l['montant_fichier'] !== null && abs($l['montant_fichier'] - $m) > 1) title="Montant dans le fichier : {{ fcfa($l['montant_fichier'], false) }}" @endif>{{ fcfa($m, false) }}</td>
                                            @if ($blocApercu['a_quantites_realisees'])<td class="text-right tabular-nums">{{ $l['quantite_realisee'] !== null ? rtrim(rtrim(number_format($l['quantite_realisee'], 3, ',', ' '), '0'), ',') : '' }}</td>@endif
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                            <tfoot class="bg-slate-50 text-sm font-semibold"><tr><td></td><td class="px-4 py-2">Total HT recalculé</td><td colspan="3"></td><td class="px-4 py-2 text-right tabular-nums">{{ fcfa($blocApercu['total_calcule'], false) }}</td>@if ($blocApercu['a_quantites_realisees'])<td></td>@endif</tr></tfoot>
                        </table>
                    </div>
                </x-card>
            @endif
        @endif
    @endif
</div>

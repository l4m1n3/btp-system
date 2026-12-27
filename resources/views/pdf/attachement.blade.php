@extends('pdf._layout', ['titre' => 'Attachement n°'.$attachement->numero])
@section('contenu')
@php
    $q3 = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 3, ',', ' '), '0'), ',');
    $devis = $chantier->devis;
    $sites = $devis->sites;
    $avecPeriode = $precedent !== null; // « précédent » et « période » n'ont de sens qu'à partir du 2e attachement
    $ttc = $devis->ttc($calcul->totalRealise);
    $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
@endphp
<h1>Attachement n°{{ $attachement->numero }} du {{ date_fr($attachement->date_attachement) }}{{ $attachement->estValide() ? '' : ' (brouillon)' }}</h1>
<p class="muted">
    {{ $chantier->nom }} ({{ $chantier->code }})
    @if ($chantier->marche) · Marché {{ $chantier->marche->reference }} — {{ $chantier->marche->client->nom }} @endif
    · Contrôleur : {{ $attachement->controleur ?: '—' }}
</p>

<table class="kpi">
    <tr>
        <td><div class="l">Montant du devis HT</div><div class="v">{{ fcfa($calcul->totalPrevu) }}</div></td>
        <td><div class="l">Réalisé cumulé HT</div><div class="v">{{ fcfa($calcul->totalRealise) }}</div></td>
        <td><div class="l">{{ $precedent ? 'Attachement n°'.$precedent->numero.' (précédent)' : 'Précédent' }}</div><div class="v">{{ $precedent ? fcfa($calcul->totalPrecedent) : '—' }}</div></td>
        <td><div class="l">Réalisé sur la période HT</div><div class="v">{{ fcfa($calcul->totalPeriode()) }}</div></td>
        <td><div class="l">Avancement</div><div class="v">{{ number_format($calcul->avancement(), 2, ',', ' ') }} %</div></td>
    </tr>
</table>

<table>
    <thead style="display: table-header-group">
        <tr><th>N°</th><th>Désignation</th><th>U</th><th class="r">Qté marché</th><th class="r">PU</th><th class="r">Montant marché</th>@if ($avecPeriode)<th class="r">Qté précéd.</th>@endif @foreach ($sites as $s)<th class="r" style="white-space: normal">Qté {{ $s->nom }}</th>@endforeach<th class="r">Qté cumulée</th><th class="r">Taux %</th><th class="r">Montant exécuté</th>@if ($avecPeriode)<th class="r">Période</th>@endif</tr>
    </thead>
    <tbody>
        @foreach ($chantier->devis->lignes as $l)
            @php $c = $calcul->ligne($l->id); $pad = 'padding-left: '.(($l->niveau - 1) * 8 + 6).'px'; @endphp
            @if (! $l->estPoste())
                <tr>
                    <td class="b">{{ $l->numero }}</td><td class="b" colspan="4" style="{{ $pad }}">{{ $l->designation }}</td>
                    <td class="r b">{{ $c['prevu'] > 0 ? $f($c['prevu']) : '' }}</td>@if ($avecPeriode)<td></td>@endif @foreach ($sites as $s)<td></td>@endforeach<td></td>
                    <td class="r">{{ $c['pct'] !== null ? number_format($c['pct'], 1, ',', ' ') : '' }}</td>
                    <td class="r b">{{ $c['realise'] > 0 ? $f($c['realise']) : '' }}</td>
                    @if ($avecPeriode)<td class="r b">{{ $c['realise'] - $c['precedent'] != 0 ? $f($c['realise'] - $c['precedent']) : '' }}</td>@endif
                </tr>
            @else
                @php $d = $details[$l->id] ?? null; @endphp
                <tr>
                    <td>{{ $l->numero }}</td><td style="{{ $pad }}">{{ \Illuminate\Support\Str::limit($l->designation, 110) }}{{ $l->modifiee_par_avenant ? ' (avenant)' : '' }}@if ($d['observation'] ?? null)<br><i style="color: #92400e">Obs. : {{ $d['observation'] }}</i>@endif</td><td>{{ $l->unite }}</td>
                    <td class="r">{{ $l->estPm() ? 'PM' : $q3($l->quantite) }}</td>
                    <td class="r">{{ $l->prix_unitaire !== null ? $f($l->prix_unitaire) : '' }}</td>
                    <td class="r">{{ $f($c['prevu']) }}</td>
                    @if ($avecPeriode)<td class="r">{{ $c['qte_prec'] ? $q3($c['qte_prec']) : '' }}</td>@endif
                    @foreach ($sites as $s)<td class="r">{{ ($d['sites'][$s->id] ?? 0) ? $q3($d['sites'][$s->id]) : '' }}</td>@endforeach
                    <td class="r b">{{ $c['qte'] ? $q3($c['qte']) : '' }}</td>
                    <td class="r">{{ $c['pct'] !== null && $c['qte'] ? number_format($c['pct'], 1, ',', ' ') : '' }}</td>
                    <td class="r">{{ $c['realise'] ? $f($c['realise']) : '' }}</td>
                    @if ($avecPeriode)<td class="r">{{ $c['realise'] - $c['precedent'] != 0 ? $f($c['realise'] - $c['precedent']) : '' }}</td>@endif
                </tr>
            @endif
        @endforeach
        <tr class="total">
            <td></td><td colspan="4">TOTAL HT</td><td class="r">{{ $f($calcul->totalPrevu) }}</td>@if ($avecPeriode)<td></td>@endif @foreach ($sites as $s)<td></td>@endforeach<td></td>
            <td class="r">{{ number_format($calcul->avancement(), 2, ',', ' ') }} %</td><td class="r">{{ $f($calcul->totalRealise) }}</td>@if ($avecPeriode)<td class="r">{{ $f($calcul->totalPeriode()) }}</td>@endif
        </tr>
        @foreach ([['TVA '.$devis->tauxTvaTexte().' %', $devis->tva(...)], ['TOTAL TTC', $devis->ttc(...)]] as [$libelle, $calc])
            <tr class="total">
                <td></td><td colspan="4">{{ $libelle }}</td><td class="r">{{ $f($calc($calcul->totalPrevu)) }}</td>@if ($avecPeriode)<td></td>@endif @foreach ($sites as $s)<td></td>@endforeach<td></td>
                <td></td><td class="r">{{ $f($calc($calcul->totalRealise)) }}</td>@if ($avecPeriode)<td class="r">{{ $f($calc($calcul->totalRealise) - $calc($calcul->totalPrecedent)) }}</td>@endif
            </tr>
        @endforeach
    </tbody>
</table>

<p style="margin-top: 12px"><b>Montant de l'attachement arrêté à la somme de : {{ \App\Support\MontantEnLettres::fcfa($ttc) }} TTC{{ $avecPeriode ? ' (cumul)' : '' }}</b></p>

@if ($calcul->depassementsFermes && $attachement->motif_depassement)
    <p style="margin-top: 10px"><b>Motif des dépassements de quantités :</b> {{ $attachement->motif_depassement }}</p>
@endif
@if ($attachement->observations)
    <p style="margin-top: 10px"><b>Observations :</b> {{ $attachement->observations }}</p>
@endif

<table style="margin-top: 28px">
    <tr>
        <td style="width: 33%; border: none"><b>L'entreprise</b><br><br><br><br></td>
        <td style="width: 33%; border: none"><b>Le contrôleur</b><br>{{ $attachement->controleur }}<br><br><br></td>
        <td style="width: 33%; border: none"><b>Le maître d'ouvrage</b><br>{{ $chantier->marche?->client->nom }}<br><br><br><br></td>
    </tr>
</table>
@endsection

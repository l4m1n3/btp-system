<?php

namespace App\Models;

use App\Enums\StatutDecompte;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Decompte extends Model
{
    protected $fillable = [
        'marche_id', 'attachement_id', 'numero', 'date_decompte', 'montant_ht', 'net_a_payer', 'montant_paye',
        'date_paiement', 'statut', 'observations',
    ];

    protected function casts(): array
    {
        return [
            'statut' => StatutDecompte::class,
            'date_decompte' => 'date',
            'date_paiement' => 'date',
            'montant_ht' => 'decimal:2',
            'net_a_payer' => 'decimal:2',
            'montant_paye' => 'decimal:2',
        ];
    }

    public function marche(): BelongsTo
    {
        return $this->belongsTo(Marche::class);
    }

    public function attachement(): BelongsTo
    {
        return $this->belongsTo(Attachement::class);
    }

    public function encaissements(): HasMany
    {
        return $this->hasMany(Encaissement::class)->orderBy('date_encaissement')->orderBy('id');
    }

    /** Montant attendu du client : net à payer saisi, sinon calculé depuis les taux du marché. */
    public function getNetDuAttribute(): float
    {
        return $this->net_a_payer !== null ? (float) $this->net_a_payer : $this->marche->netAPayer((float) $this->montant_ht);
    }

    public function getResteAEncaisserAttribute(): float
    {
        return in_array($this->statut, [StatutDecompte::Paye, StatutDecompte::Rejete], true)
            ? 0.0 : max(0.0, $this->net_du - (float) $this->montant_paye);
    }
}

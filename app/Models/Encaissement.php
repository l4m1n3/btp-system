<?php

namespace App\Models;

use App\Enums\ModePaiement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Paiement reçu du client pour un décompte (un décompte peut en avoir plusieurs). */
class Encaissement extends Model
{
    protected $fillable = ['decompte_id', 'date_encaissement', 'montant', 'mode_paiement', 'reference', 'saisi_par'];

    protected function casts(): array
    {
        return ['date_encaissement' => 'date', 'montant' => 'decimal:2', 'mode_paiement' => ModePaiement::class];
    }

    public function decompte(): BelongsTo
    {
        return $this->belongsTo(Decompte::class);
    }
}

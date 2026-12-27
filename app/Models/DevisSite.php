<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Site d'exécution couvert par un devis : une colonne « Qté exécutée » par site dans l'attachement. */
class DevisSite extends Model
{
    protected $table = 'devis_sites';

    protected $fillable = ['devis_id', 'nom', 'ordre'];

    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class);
    }
}

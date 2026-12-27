<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttachementLigne extends Model
{
    protected $fillable = ['attachement_id', 'devis_ligne_id', 'quantite_cumulee', 'quantites_sites', 'observation'];

    protected function casts(): array
    {
        return ['quantite_cumulee' => 'decimal:3', 'quantites_sites' => 'array'];
    }

    public function attachement(): BelongsTo
    {
        return $this->belongsTo(Attachement::class);
    }

    public function devisLigne(): BelongsTo
    {
        return $this->belongsTo(DevisLigne::class);
    }
}

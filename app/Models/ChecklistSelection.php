<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Los criterios que la IA eligió para el checklist de una versión de un procedimiento largo. */
class ChecklistSelection extends Model
{
    protected $fillable = ['regulation_version_id', 'steps_hash', 'numeros', 'model'];

    protected function casts(): array
    {
        return [
            'numeros' => 'array',
        ];
    }

    public function regulationVersion(): BelongsTo
    {
        return $this->belongsTo(RegulationVersion::class);
    }
}

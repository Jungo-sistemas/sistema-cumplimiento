<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Un archivo del Anexo 8 de una solicitud de inversión. Una solicitud puede tener varios.
class InvestmentRequestFile extends Model
{
    // Cuántos archivos se pueden adjuntar por solicitud (lo usan la validación y el formulario).
    public const MAX_PER_REQUEST = 5;

    protected $fillable = [
        'file_path',
        'original_name',
        'mime_type',
        'file_size',
    ];

    public function investmentRequest()
    {
        return $this->belongsTo(InvestmentRequest::class);
    }
}

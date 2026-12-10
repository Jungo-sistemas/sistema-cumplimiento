<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Un archivo del Anexo 8 de una solicitud de inversión. Una solicitud puede tener varios.
class InvestmentRequestFile extends Model
{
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

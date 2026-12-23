<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

/** Objetivo estratégico de una unidad de negocio con su meta del año, en texto (Excel "Hoshins"). */
class GroupObjective extends Model
{
    protected $table = 'cascadeo_group_objectives';

    protected $fillable = ['group_unit_id', 'year', 'number', 'objective', 'target', 'sort_order'];

    protected $casts = [
        'year'   => 'integer',
        'number' => 'integer',
    ];

    public function unit()
    {
        return $this->belongsTo(GroupUnit::class, 'group_unit_id');
    }
}

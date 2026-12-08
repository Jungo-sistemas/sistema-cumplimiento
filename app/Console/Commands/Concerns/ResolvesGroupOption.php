<?php

namespace App\Console\Commands\Concerns;

use App\Models\Company;
use App\Models\Group;

/**
 * El grupo con el que trabajan los comandos de usuarios: el de --group=ID o, si no viene, el de la
 * empresa VIDENCI (el grupo VIGIA). El comando que lo use debe declarar la opción {--group=}.
 */
trait ResolvesGroupOption
{
    private function group(): ?Group
    {
        $groupId = $this->option('group') ?: Company::query()
            ->where('otras', false)
            ->whereRaw('UPPER(name) = ?', ['VIDENCI'])
            ->value('group_id');

        return $groupId ? Group::find($groupId) : null;
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\OrgNode;
use Illuminate\Http\Request;

class CascadeoController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless($user->canAccessCascadeo(), 403);

        // Temporal: lista lo que el usuario puede ver, para validar el árbol y los permisos
        // mientras se construye la pantalla de supervisor.
        $visibleNodes = OrgNode::whereIn('id', $user->visibleOrgNodeIds())
            ->with(['parent', 'users:id,name'])
            ->orderBy('id')
            ->get();

        return view('cascadeo.index', compact('visibleNodes'));
    }
}

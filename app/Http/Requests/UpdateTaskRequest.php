<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check()
            && (auth()->user()->isAdmin() || auth()->user()->isOperative());
    }

    public function rules(): array
    {
        $user = $this->user();

        return [
            'title' => ['required', 'string', 'max:160'],

            'description' => ['nullable', 'string', 'max:2000'],

            'due_date' => ['nullable', 'date'],

            'responsible_user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(function ($query) use ($user) {
                    $requirement = $this->route('requirement');
                    // El responsable actual de la tarea y el del activo, que la pantalla conserva
                    // aunque ya sean de otra empresa.
                    $current = [
                        $this->route('task')?->users()->value('users.id'),
                        $requirement?->asset?->responsible_user_id,
                    ];

                    if ($user->isGlobalScope()) {
                        return;
                    }
                    if ($user->hasGroupScope()) {
                        $query->where('group_id', $user->group_id);
                    } elseif ($user->hasMultipleCompanies()) {
                        \App\Models\User::whereInCompany($query, (int) $requirement?->company_id, $current);
                    } else {
                        \App\Models\User::whereInCompany($query, (int) $user->company_id, $current);
                    }
                }),
            ],
        ];
    }
}
<?php

namespace App\Cascadeo\Models;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Unidad de negocio de la vista de grupo (Excel "Hoshins" y archivos de KPIs y metas mensuales).
 * La que tiene empresa con el Cascadeo (MDI) liga a su árbol completo; las demás muestran sus
 * objetivos y KPIs.
 */
class GroupUnit extends Model
{
    protected $table = 'cascadeo_group_units';

    protected $fillable = ['name', 'company_id', 'sort_order', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function objectives()
    {
        return $this->hasMany(GroupObjective::class)->orderBy('sort_order')->orderBy('number');
    }

    public function kpis()
    {
        return $this->hasMany(GroupKpi::class)->orderBy('sort_order');
    }

    /** ¿Hay unidades cargadas? Sin ellas no hay vista de grupo y todo sigue como antes. */
    public static function anyActive(): bool
    {
        return self::where('is_active', true)->exists();
    }

    /** Raíz del Cascadeo de su empresa (Dirección MDI), si la empresa tiene el Cascadeo. */
    public function cascadeoRoot(): ?OrgNode
    {
        if (! $this->company_id || ! in_array($this->company_id, config('cascadeo.company_ids', []), true)) {
            return null;
        }

        return OrgNode::whereNull('parent_id')->where('company_id', $this->company_id)->where('is_active', true)->orderBy('id')->first();
    }

    /**
     * Qué incluye la unidad (leyenda de cascadeo.grupo.cobertura): estratégico + operativo, operativo
     * propuesto o solo estratégico. null si la unidad no está en la lista.
     *
     * @return array{key: string, label: string, short: string}|null
     */
    public function coverage(): ?array
    {
        $map  = config('cascadeo.grupo.cobertura.unidades', []);
        $name = collect(array_keys($map))->first(fn ($k) => self::normalize($k) === self::normalize($this->name));
        $type = $name !== null ? config("cascadeo.grupo.cobertura.tipos.{$map[$name]}") : null;

        return $type ? ['key' => $map[$name]] + $type : null;
    }

    /**
     * Leyenda de la unidad de negocio de una empresa (MDI → "Incluye: estratégico + operativo"), con el
     * nombre de la unidad. null si la empresa no está en la vista de grupo o la unidad no tiene leyenda.
     *
     * @return array{key: string, label: string, short: string, unit: string}|null
     */
    public static function legendForCompany(?int $companyId): ?array
    {
        if (! $companyId) {
            return null;
        }
        $unit     = self::where('company_id', $companyId)->where('is_active', true)->orderBy('sort_order')->first();
        $coverage = $unit?->coverage();

        return $coverage ? $coverage + ['unit' => $unit->name] : null;
    }

    /**
     * La unidad con ese nombre (sin importar mayúsculas ni acentos), o una nueva ligada a su empresa
     * con cascadeo.grupo.unidades.
     *
     * @return array{0: self, 1: ?string} la unidad y un aviso si no se pudo ligar a su empresa
     */
    public static function findOrCreateByName(string $name, int $appearance = 0): array
    {
        [$companyId, , $warning] = self::companyFor($name);

        $unit = self::all()->first(fn (self $u) => self::normalize($u->name) === self::normalize($name));
        if ($unit) {
            return [$unit, null];
        }

        return [self::create([
            'name'       => $name,
            'company_id' => $companyId,
            'sort_order' => self::sortOrderFor($name, $appearance),
        ]), $warning];
    }

    /** @return array{0: ?int, 1: ?string, 2: ?string} id y nombre de la empresa, y aviso si no se ligó */
    public static function companyFor(string $unit): array
    {
        $map = collect(config('cascadeo.grupo.unidades', []));
        $key = $map->keys()->first(fn ($k) => self::normalize($k) === self::normalize($unit));

        if ($key === null) {
            return [null, null, "{$unit}: no está en cascadeo.grupo.unidades, queda sin empresa."];
        }
        if ($map[$key] === null) {
            return [null, null, null];
        }

        $company = Company::whereRaw('UPPER(name) = ?', [mb_strtoupper($map[$key])])->first();

        return $company
            ? [$company->id, $company->name, null]
            : [null, null, "{$unit}: no existe la empresa \"{$map[$key]}\", queda sin empresa."];
    }

    /** Orden de cascadeo.grupo.unidades; las que no están ahí, al final en el orden en que llegaron. */
    public static function sortOrderFor(string $unit, int|false $appearance): int
    {
        $keys  = array_keys(config('cascadeo.grupo.unidades', []));
        $index = collect($keys)->search(fn ($k) => self::normalize($k) === self::normalize($unit));

        return $index !== false ? $index + 1 : 100 + (int) $appearance;
    }

    public static function normalize(mixed $value): string
    {
        return preg_replace('/\s+/u', ' ', trim(Str::ascii(mb_strtolower((string) $value))));
    }
}

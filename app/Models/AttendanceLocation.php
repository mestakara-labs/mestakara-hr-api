<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lokasi absen: titik koordinat + radius (tabel attendance_locations). Dipasang ke regu lewat work_group_locations.
 * Nonaktif = tidak dikirim ke HP dan tidak dipakai cek area; absen lama tetap menunjuk lokasi ini.
 */
#[Fillable(['name', 'sub_unit_id', 'latitude', 'longitude', 'radius_m', 'is_active', 'notes', 'updated_by'])]
class AttendanceLocation extends Model
{
    use Auditable, HasUuids;

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'radius_m' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** Penanda "terakhir diubah oleh" bukan isian yang perlu dicatat. */
    public function auditExcluded(): array
    {
        return ['updated_by'];
    }

    public function subUnit(): BelongsTo
    {
        return $this->belongsTo(SubUnit::class);
    }

    public function workGroups(): BelongsToMany
    {
        return $this->belongsToMany(WorkGroup::class, 'work_group_locations');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AttendanceEvent::class);
    }

    /** @param  Builder<AttendanceLocation>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** Ringkasan untuk resource lain: { id, name, latitude, longitude, radius_m, is_active }. */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'radius_m' => $this->radius_m,
            'is_active' => $this->is_active,
        ];
    }
}

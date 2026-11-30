<?php

namespace Tests\Feature\Attendance;

use App\Enums\AuditEntity;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pengaturan aturan Konversi Finger Print (GET/PUT /fingerprint-conversion-settings): dilihat pemegang absensi.kelola,
 * diubah hanya Superadmin (master.kelola), tercatat di Log Audit.
 */
class FingerprintConversionSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_to_night_shift_carry_over_on(): void
    {
        Sanctum::actingAs(User::factory()->subUnitAdmin()->create());

        $this->getJson('/api/v1/fingerprint-conversion-settings')
            ->assertOk()
            ->assertJsonPath('data.night_shift_carry_over', true)
            ->assertJsonPath('data.updated_by', null);
    }

    public function test_superadmin_updates_and_change_is_audited(): void
    {
        $superadmin = User::factory()->create();
        Sanctum::actingAs($superadmin);

        $this->putJson('/api/v1/fingerprint-conversion-settings', ['night_shift_carry_over' => false])
            ->assertOk()
            ->assertJsonPath('data.night_shift_carry_over', false)
            ->assertJsonPath('data.updated_by', ['id' => $superadmin->id, 'name' => $superadmin->name]);

        $log = AuditLog::query()->where('entity_type', AuditEntity::FingerprintConversionSetting)->sole();
        $this->assertSame([['field' => 'night_shift_carry_over', 'old_value' => 'ya', 'new_value' => 'tidak']], $log->changes);
    }

    public function test_sub_unit_admin_cannot_update(): void
    {
        Sanctum::actingAs(User::factory()->subUnitAdmin()->create());

        $this->putJson('/api/v1/fingerprint-conversion-settings', ['night_shift_carry_over' => false])->assertForbidden();
    }

    public function test_validates_the_toggle(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/fingerprint-conversion-settings', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.night_shift_carry_over.0', 'Aturan shift malam wajib diisi');
    }
}

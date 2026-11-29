<?php

namespace Tests\Feature\Mobile;

use App\Enums\UserRole;
use App\Jobs\SendMobilePush;
use App\Models\Employee;
use App\Models\MobileNotification;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Pengujian push FCM: token push per perangkat terikat (/mobile/devices/push-token) dan pengiriman setiap notifikasi
 * aplikasi lewat App\Jobs\SendMobilePush. FCM & OAuth Google dipalsukan (Http::fake); kunci service account dibuat
 * khusus untuk pengujian.
 */
class PushNotificationTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private const FCM_URL = 'https://fcm.googleapis.com/v1/projects/mestakara-test/messages:send';

    private Employee $employee;

    private User $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employee = $this->employeeWithAssignment(SubUnit::factory()->create(), attributes: ['name' => 'Siti']);
        $this->account = $this->mobileAccount($this->employee);
        $this->configureFcm();
    }

    public function test_push_token_is_stored_on_the_bound_device_and_moved_from_other_accounts(): void
    {
        // HP yang sama sebelumnya dipakai akun lain: tokennya dikosongkan di sana.
        $other = $this->mobileAccount($this->employeeWithAssignment(SubUnit::factory()->create()));
        $this->mobileHeaders($other, 'hp-lama');
        UserDevice::query()->where('user_id', $other->id)->update(['push_token' => 'token-hp']);

        $this->withHeaders($this->mobileHeaders($this->account))
            ->postJson('/api/v1/mobile/devices/push-token', ['token' => 'token-hp', 'platform' => 'android'])
            ->assertNoContent();

        $this->assertSame('token-hp', $this->boundDevice($this->account)->push_token);
        $this->assertNull($this->boundDevice($other)->push_token);

        $this->postJson('/api/v1/mobile/devices/push-token', ['platform' => 'windows'])->assertUnprocessable();
    }

    public function test_delete_and_logout_clear_the_push_token(): void
    {
        $headers = $this->mobileHeaders($this->account);
        $this->withHeaders($headers)->postJson('/api/v1/mobile/devices/push-token', ['token' => 'token-hp'])->assertNoContent();
        $this->withHeaders($headers)->deleteJson('/api/v1/mobile/devices/push-token', ['token' => 'token-hp'])->assertNoContent();
        $this->assertNull($this->boundDevice($this->account)->push_token);

        $this->withHeaders($headers)->postJson('/api/v1/mobile/devices/push-token', ['token' => 'token-hp'])->assertNoContent();
        $this->withHeaders($headers)->postJson('/api/v1/mobile/logout')->assertOk();
        $this->assertNull($this->boundDevice($this->account)->push_token);
    }

    public function test_new_notification_is_pushed_to_the_bound_device(): void
    {
        $this->fakeGoogle();
        $this->boundDeviceWithToken('token-hp');

        MobileNotification::toEmployee($this->employee, 'payslip_published', 'Slip upah terbit', 'Slip upah Oktober 2026 sudah bisa dilihat.');
        $notification = MobileNotification::query()->sole();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            && count(explode('.', $request['assertion'])) === 3);
        Http::assertSent(fn (Request $request) => $request->url() === self::FCM_URL
            && $request->hasHeader('Authorization', 'Bearer akses-uji')
            && $request['message']['token'] === 'token-hp'
            && $request['message']['notification'] === ['title' => 'Slip upah terbit', 'body' => 'Slip upah Oktober 2026 sudah bisa dilihat.']
            && (array) $request['message']['data'] === ['type' => 'payslip_published', 'id' => $notification->id, 'route' => '/payslips']
            && $request['message']['android'] === ['priority' => 'high', 'notification' => ['channel_id' => 'server_notice']]);
    }

    public function test_rejected_token_is_removed_and_nothing_is_sent_without_token_or_config(): void
    {
        $this->fakeGoogle(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404);
        $this->boundDeviceWithToken('token-mati');

        MobileNotification::toEmployee($this->employee, 'request_approved', 'Izin disetujui', 'Izin Anda disetujui.');
        $this->assertNull($this->boundDevice($this->account)->push_token);

        // Tanpa token: tidak ada panggilan ke FCM.
        MobileNotification::toEmployee($this->employee, 'request_approved', 'Izin disetujui', 'Izin Anda disetujui.');
        Http::assertSentCount(2);   // token OAuth + satu pesan pertama

        // FCM belum dikonfigurasi: dilewati.
        config(['services.fcm.project_id' => null]);
        $this->boundDeviceWithToken('token-baru');
        MobileNotification::toEmployee($this->employee, 'request_approved', 'Izin disetujui', 'Izin Anda disetujui.');
        Http::assertSentCount(2);
    }

    public function test_temporary_failure_is_retried_by_the_queue(): void
    {
        $this->fakeGoogle(['error' => ['status' => 'UNAVAILABLE']], 503);
        $this->boundDeviceWithToken('token-hp');

        $this->expectException(RuntimeException::class);
        app()->call([new SendMobilePush($this->account->id, 'Judul', 'Isi', ['type' => 'x', 'id' => '1', 'route' => '']), 'handle']);
    }

    public function test_revoking_the_role_sends_a_data_only_push(): void
    {
        $this->fakeGoogle();
        $this->account->update(['role' => UserRole::Superadmin]);
        $this->boundDeviceWithToken('token-hp');
        Sanctum::actingAs(User::factory()->create());

        $this->deleteJson("/api/v1/admin-accounts/{$this->account->id}")->assertOk();

        Http::assertSent(fn (Request $request) => $request->url() === self::FCM_URL
            && ! isset($request['message']['notification'])
            && ((array) $request['message']['data'])['type'] === 'role_revoked');
    }

    /** Konfigurasi FCM dengan service account palsu (kunci RSA dibuat saat pengujian). */
    private function configureFcm(): void
    {
        $opensslConfig = tempnam(sys_get_temp_dir(), 'cnf');
        file_put_contents($opensslConfig, "[req]\ndistinguished_name=req\n");
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $opensslConfig];
        $privateKey = '';
        openssl_pkey_export(openssl_pkey_new($options), $privateKey, null, $options);

        $credentials = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($credentials, json_encode(['client_email' => 'push@mestakara-test.iam.gserviceaccount.com', 'private_key' => $privateKey]));
        config(['services.fcm.project_id' => 'mestakara-test', 'services.fcm.credentials' => $credentials]);
    }

    /** OAuth Google selalu berhasil; jawaban FCM bisa diatur. */
    private function fakeGoogle(array $fcmBody = ['name' => 'projects/mestakara-test/messages/1'], int $fcmStatus = 200): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'akses-uji', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response($fcmBody, $fcmStatus),
        ]);
    }

    private function boundDeviceWithToken(string $token): void
    {
        $this->mobileHeaders($this->account);
        Auth::forgetGuards();
        UserDevice::query()->where('user_id', $this->account->id)->whereNull('unbound_at')->update(['push_token' => $token]);
    }

    private function boundDevice(User $user): UserDevice
    {
        return UserDevice::query()->where('user_id', $user->id)->whereNull('unbound_at')->sole();
    }
}

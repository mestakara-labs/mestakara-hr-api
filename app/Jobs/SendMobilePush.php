<?php

namespace App\Jobs;

use App\Models\MobileNotification;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Mobile\FcmClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * KIRIM PUSH FCM ke HP yang terikat ke akun (lewat antrean). Di server, worker dijalankan scheduler tiap menit
 * (routes/console.php), jadi push bisa tertunda hingga ± 1 menit.
 *
 *   - Dilewati bila FCM belum dikonfigurasi, akun nonaktif, atau perangkat terikat tidak punya token push.
 *   - Token yang ditolak FCM (UNREGISTERED / INVALID_ARGUMENT) dihapus dari perangkat.
 *   - Gagal sementara dicoba ulang ($tries) dengan jeda ($backoff); setelah itu tercatat di failed_jobs.
 *
 * Isi pesan: notification { title, body } (null = pesan data saja; channel Android "server_notice") +
 * data { type, id, route } (semua teks; route = rute aplikasi, bawaan "/notifications").
 */
class SendMobilePush implements ShouldQueue
{
    use Queueable;

    /** Rute aplikasi yang dibuka saat push diketuk, per jenis notifikasi. */
    public const ROUTES = ['payslip_published' => '/payslips'];

    public const DEFAULT_ROUTE = '/notifications';

    public int $tries = 3;

    /** @var list<int> jeda percobaan ulang (detik) */
    public array $backoff = [30, 120];

    /**
     * @param  array<string, string>  $data
     */
    public function __construct(
        public string $userId,
        public ?string $title,
        public ?string $body,
        public array $data,
    ) {}

    /** Push untuk satu notifikasi aplikasi (baris mobile_notifications). */
    public static function forNotification(MobileNotification $notification): self
    {
        return new self($notification->user_id, $notification->title, $notification->body, [
            'type' => $notification->type,
            'id' => $notification->id,
            'route' => self::ROUTES[$notification->type] ?? self::DEFAULT_ROUTE,
        ]);
    }

    /** Pesan data saja (tanpa pop-up), mis. { type: "role_revoked" } supaya aplikasi memuat ulang /me. */
    public static function dataOnly(User $user, string $type): self
    {
        return new self($user->id, null, null, ['type' => $type, 'id' => '', 'route' => '']);
    }

    public function handle(FcmClient $fcm): void
    {
        if (! $fcm->isConfigured()) {
            return;
        }

        $device = UserDevice::query()
            ->whereNull('unbound_at')
            ->whereNotNull('push_token')
            ->whereHas('user', fn ($query) => $query->whereKey($this->userId)->where('is_active', true))
            ->latest('bound_at')
            ->first();
        if ($device === null) {
            return;
        }

        $notification = $this->title === null ? null : ['title' => $this->title, 'body' => (string) $this->body];
        if ($fcm->send($device->push_token, $notification, $this->data) === FcmClient::INVALID_TOKEN) {
            $device->update(['push_token' => null, 'push_token_updated_at' => now()]);
        }
    }
}

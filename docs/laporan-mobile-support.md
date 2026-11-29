# Laporan Backend: Fitur Penunjang Aplikasi Mobile (Tahap 1 & 2)

Tanggal: 18 November 2026 · Cabang: `feat/mobile-support` (repo api, **belum di-push**)
Acuan: `web/docs/prompt-backend-mobile.md`, `mobile/docs/API-MOBILE.md`, `mobile/lib/mock/*.dart`, PRD v0.3 bagian 8–9.

## 1. Ringkasan

Semua bagian A–G dikerjakan. Urutan commit di cabang:

| Commit | Isi |
|---|---|
| `40511ae` | **Baseline**: perubahan RBAC sub unit & log audit yang sebelumnya *belum di-commit* di `feat/phase-1` (tidak ditulis ulang, hanya disimpan sebagai dasar cabang). `feat/phase-1` sendiri tidak diubah. |
| `67cca17` | A — akun karyawan, perangkat, auth mobile |
| `503c191` | B — Lokasi Absen & lokasi per regu |
| `be095f7` | C — penerimaan absen mobile, absen oleh atasan, Absen Bertanda |
| `e795743` | D — Mood & Curhat |
| `e20facf` | F — layanan mandiri tahap 2 |
| `14312bf`, `b7ed1e9` | E — blok mobile di dashboard + `GET /dashboard/mobile-summary` |

Bagian E dikerjakan setelah F karena butuh data pengajuan (`pending_verifications`).

**Migrasi belum dijalankan di database lokal** (7 migrasi berstatus *Pending*). `php artisan migrate --pretend` sudah dicek di MySQL dan SQL-nya benar. Semua migrasi hanya **menambah** tabel/kolom atau melonggarkan kolom (`users.role`, `users.email` jadi boleh kosong); tidak ada data lama yang dihapus atau diubah, kecuali `users.registration_number` yang diisi dari karyawan pemilik akun.

## 2. Hasil test

Seluruh suite dijalankan per kelompok (mesin kehabisan memori bila sekaligus):

| Kelompok | Hasil |
|---|---|
| Activation, Assignment, Audit, Auth, AuthTest | 83 lulus |
| Attendance, Schedule, Termination, Transfer | 97 lulus |
| Employee, Organization, Dashboard | 105 lulus |
| Payroll (+ PayslipTest) | 77 lulus |
| **Mobile (baru)**: MobileAuth, MobileAccount, AttendanceLocation, MobileAttendance, Wellbeing, SelfService, Payslip, MobileDashboard | 57 lulus |

Tidak ada test yang gagal. Test lama yang disesuaikan: `RouteAbilityTest` (route `/mobile/*` dijaga middleware `mobile`, bukan ability web) dan `UserAccountTest` (ability Admin Sub Unit bertambah 3).

## 3. Hak akses

Ability baru di `App\Enums\Ability`; matriks di `UserRole::abilities()`:

| Ability | Admin SDM | Admin Sub Unit |
|---|---|---|
| `lokasi-absen.kelola` | ✓ | – |
| `akun-mobile.lihat` | ✓ | ✓ (karyawan sub unitnya hari ini) |
| `akun-mobile.bantu` | ✓ | ✓ (karyawan sub unitnya; akun **berperan web** hanya oleh pemilik `akun.kelola`) |
| `akun-mobile.kelola` | ✓ | – |
| `absen-bertanda.tinjau` | ✓ | ✓ (sub unit pada tanggal absen) |
| `mood.lihat` | ✓ | – |
| `pengajuan.verifikasi` | ✓ | – |
| `layanan-mandiri.atur` | ✓ | – |

- Akun **tanpa peran** = hanya aplikasi mobile. Login web → 403 `"Akun ini tidak punya akses web."`. Semua route web kini memakai middleware `web-account`, yang menolak akun tanpa peran **dan** token aplikasi mobile.
- Token web tidak bisa dipakai di `/mobile/*` (401 `token_invalid`).

## 4. Kontrak API web admin (prefix `/api/v1`, respons `{ success, message, data, errors? }`)

Daftar berhalaman: `data = { items, meta: { current_page, per_page, total, last_page, ... } }`. `per_page=all` didukung di semua daftar baru, termasuk yang diminta web: `/attendance-locations`, `/mobile-accounts`, `/leave-recap`, `/payslips`.

### A. Akun & Perangkat
| Endpoint | Ability | Catatan |
|---|---|---|
| `GET /mobile-accounts` | akun-mobile.lihat | Satu baris per karyawan (Aktif atau sudah punya akun). Query: `search, filter (casual_without_account\|never_logged_in\|has_pending_events\|inactive), employment_status, sub_unit_id, capability (clock_self\|clock_subordinates\|approve), page, per_page`. Item sesuai dokumen, ditambah `employee.active_status` dan `account.has_web_access`. |
| `GET /mobile-accounts/summary` | akun-mobile.lihat | Sesuai dokumen. |
| `GET /mobile-accounts/{user}` | akun-mobile.lihat | Item + `device` lengkap (`device_id` disamarkan), `tokens.refresh_expires_at`, `history[] {event, label, actor_name, device_name, note, created_at}`, `month_summary {month, present_days, late_minutes, outside_area_count, subordinate_events_recorded}`, `cached_locations_count`. |
| `POST /mobile-accounts` | akun-mobile.kelola | `{employee_id, username?, password}` → 201 baris daftar. 422: karyawan nonaktif, sudah punya akun, tanpa pengenal, pengenal bentrok (lintas kolom, tanpa beda huruf besar/kecil). |
| `POST /mobile-accounts/bulk` | akun-mobile.kelola | `{employee_ids}` → `{created: [{employee_id, user_id, name, login_hint, password}], failed: [{employee_id, name, reason}]}`. Kata sandi acak `4 huruf + 4 angka`, hanya muncul sekali. |
| `PUT /mobile-accounts/{user}` | akun-mobile.kelola | `{username}` (`null` = hapus). Disimpan huruf kecil. |
| `POST /mobile-accounts/{user}/reset-password` | akun-mobile.bantu | `{password}` → lepas HP + cabut semua token mobile. |
| `POST /mobile-accounts/{user}/unbind-device` | akun-mobile.bantu | `{reason: broken\|replaced\|lost\|other, reason_text?}` (wajib bila `other`) → `{pending_events: {count, reported_at} \| null}`. 422 bila tidak sedang terikat. |
| `POST /mobile-accounts/{user}/revoke-tokens` | akun-mobile.bantu | |
| `POST /users/{id}/activate\|deactivate` | akun.kelola | Tetap; menonaktifkan juga mencabut refresh token mobile. |

- `GET /users` hanya menampilkan akun berperan. `POST /users` untuk karyawan yang sudah punya akun mobile → akun **yang sama** diberi peran (password boleh kosong).
- `/employees` (daftar & profil): field baru `mobile_account: {id, status, device_name} | null`.
- `status` akun: `active | never_logged_in | awaiting_device | inactive`.

### B. Lokasi Absen
| Endpoint | Ability |
|---|---|
| `GET /attendance-locations?search=&status=&sub_unit_id=&page=&per_page=` | **regu.kelola** (supaya Admin Sub Unit bisa memilih di form regu) |
| `GET /attendance-locations/summary` | lokasi-absen.kelola |
| `POST /attendance-locations`, `PUT /attendance-locations/{id}`, `DELETE /attendance-locations/{id}` | lokasi-absen.kelola |
| `GET /work-groups/{id}/mobile-stats?month=YYYY-MM` | regu.kelola + sub-unit |

- Hapus lokasi yang sudah dipakai absen → 422.
- Regu: `POST/PUT /work-groups` menerima `location_ids` (tidak dikirim = tidak diubah). Admin Sub Unit hanya boleh menambah lokasi aktif. Resource regu memuat `locations: [{id, name, latitude, longitude, radius_m, is_active}]`.

### C. Absen Bertanda (absen-bertanda.tinjau)
- `GET /flagged-attendances?period=&flags[]=&review_status=&sub_unit_id=&work_group_id=&search=&sort=date&page=&per_page=`. Item sesuai dokumen, ditambah `employee.registration_number`, `status` (accepted/rejected), `reject_code`, `attendance_label`, dan `integrity.developer_mode`. Urutan bawaan: terbaru dulu; `sort=date` = terlama dulu.
- `GET /flagged-attendances/summary?period=` → `{period, total, by_flag: {...}, unreviewed, by_status: {...}, average_offline_sync_delay_minutes, supervisor_recorders}`.
- `POST /flagged-attendances/review` `{ids, note?}` → `reviewed`. 422 untuk `needs_correction` dan dinas luar yang masih `awaiting_supervisor`.
- **Tambahan:** `POST /flagged-attendances/direct-correction` `{ids, note?}` → `needs_correction` (tombol "Arahkan Koreksi").
- `corrected` terisi otomatis saat Admin SDM mengoreksi manual hari itu (lewat `AttendanceDayService`, sumber manual).

### D. Mood & Curhat (mood.lihat)
- `GET /wellbeing/summary?from=&to=&sub_unit_id=&event_type=` (bawaan 30 hari terakhir). Sesuai dokumen; `dominant` bernilai `null` bila belum ada mood.
- `GET /wellbeing/notes?...` (tidak dicatat). Item sesuai dokumen, ditambah `anonymized_at`.
- `GET /wellbeing/notes/{id}` (dicatat `opened`, `new` → `read`).
- `PUT` **atau** `PATCH /wellbeing/notes/{id}` `{status, follow_up_owner_id?, follow_up_note?}`. Penanggung jawab harus akun ber-`mood.lihat`. `needs_follow_up` → `due_at` = 2 hari kerja (Senin–Jumat, di luar Hari Libur).
- Perintah harian `hr:anonymize-wellbeing-notes` (01:30): curhat berumur lebih dari 1 tahun dianonimkan.

### E. Dasbor
- `GET /dashboard/mobile-summary` → `{month, events_this_month, casual_employees, self_clock_rate, flagged_unreviewed, casual_without_account, pending_verifications: number|null, mood_distribution: {...}|null}`. Butuh `absen-bertanda.tinjau` atau `akun-mobile.lihat`; ikut cakupan sub unit.
- Isi yang sama juga ada di `GET /dashboard` → `data.mobile`.
- `self_clock_rate` = persentase absen bulan ini yang dicatat karyawan sendiri (bukan oleh atasan).

### F. Layanan mandiri
| Endpoint | Ability | Catatan |
|---|---|---|
| `GET/POST /leave-types`, `PUT/DELETE /leave-types/{id}` | layanan-mandiri.atur | Item `{id, group, name, attendance_code (K/I/S/C), unit, attachment_rule, attachment_over_days, is_active, sort_order, requests_count}`. Hapus jenis yang sudah dipakai → 422. 7 jenis di-seed oleh migrasi. |
| `GET/PUT /self-service-settings` | layanan-mandiri.atur | Sesuai dokumen, ditambah `updated_at`. `employee_cancel_rule`: `while_pending \| never`. |
| `GET /self-service-requests?type=&status=&sub_unit_id=&period=&search=&page=` | pengajuan.verifikasi | `meta.counts = {by_type: {all, permit, leave, overtime, field_duty}, by_status: {...}}`. Item sesuai bentuk dari web-e5. |
| `GET /self-service-requests/summary?period=` | pengajuan.verifikasi | Sesuai dokumen. |
| `GET /self-service-requests/{id}` | pengajuan.verifikasi | Item + `submitted_at, employee_detail, details[{label, value}], description, attachments[{id, name, size, url}], timeline[], checks[{ok, message}], team_availability[{date, present, absent_names, total, strength, tone}]\|null, leave_accumulation{year, items, this_request_days}\|null, overtime_recap{month_label, total_hours, count, week_hours, estimated_pay\|null}\|null, field_duty_location{latitude, longitude, accuracy_m, address: null}\|null`. |
| `GET /self-service-requests/{id}/attachments/{file}` | pengajuan.verifikasi | File lampiran. |
| `POST /self-service-requests/{id}/verify` `{note?}` | pengajuan.verifikasi | Hanya `pending_hr`; 422 bila periode upah dikunci. |
| `POST /self-service-requests/verify-bulk` `{ids}` | pengajuan.verifikasi | `{verified: [id], failed: [{id, message}]}` |
| `POST /self-service-requests/{id}/reject` | pengajuan.verifikasi | `{reason_code: team_short\|attachment_invalid\|too_late\|other, reason, note_for_employee?}`; boleh juga saat masih menunggu atasan. |
| `GET /leave-recap?year=&search=&sub_unit_id=&employment_status=&page=&per_page=` | layanan-mandiri.atur | Sesuai dokumen; `employee` memuat juga `registration_number, employment_status, position_title, sub_unit_name`; `meta.year`. |
| `GET /payslips?period=&search=&status=&page=&per_page=` | layanan-mandiri.atur | `net_pay` hanya untuk `upah.kelola` (selain itu null). Item ditambah `downloaded_at`. |
| `GET /payslips/summary?period=` | layanan-mandiri.atur | `{period, locked, published, locked_at, opened, downloaded, no_account}` |
| `GET /payslips/{period}/{employee}` | layanan-mandiri.atur | Rincian slip seperti di HP + `receipt`; angka null tanpa `upah.kelola`. |
| `POST /payslips/{period}/notify` | layanan-mandiri.atur | `{notified}` |
| `POST /payslips/{period}/publish` | layanan-mandiri.atur | **Tambahan**: terbit manual bila terbit otomatis dimatikan. |

Efek verifikasi: izin/cuti mengisi `attendance_days` dengan kode jenisnya (sumber manual; izin per jam berkode K tidak mengubah absensi). Lembur membuat `overtime_entries` bersumber `mobile` lewat `OvertimeEntryService` (aturan lembur yang ada tetap berlaku). Dinas luar membuat tinjauan absen menjadi `reviewed` dan menghitung ulang rekap harian. Karyawan dan atasan mendapat notifikasi.

### G. Audit log
Entitas baru (kebab-case, sesuai enum yang ada): `akun-mobile`, `lokasi-absen`, `jenis-izin-cuti`, `aturan-pengajuan`, `pengajuan`. Aksi tetap `dibuat/diubah/dihapus`. Akun tanpa peran otomatis tercatat sebagai `akun-mobile`. Reset sandi, lepas HP, dan cabut token dicatat sebagai `diubah` dengan isian `kata_sandi` / `perangkat` / `token`. Pemasangan lokasi ke regu dicatat di entitas `regu` (isian `lokasi_absen`). Mood/curhat dan tinjauan absen bertanda **tidak** masuk audit log umum.

## 5. Kontrak API mobile (`/api/v1/mobile/*`, respons `{ data, meta? }`, error `{ message, code, data?, errors? }`)

Mengikuti `API-MOBILE.md` dan mockup. Setiap respons membawa header `x-server-time`. Waktu absen dikirim dalam ISO 8601 dengan offset `+07:00`.

| Endpoint | Catatan / beda dari mockup |
|---|---|
| `POST /login` | `{login, password, device_id, device_name, platform?, os_version?, app_version?}` → `{access_token, refresh_token, expires_in: 3600, user}`. Kode: 422 `invalid_credentials`, 403 `account_inactive` / `no_employee` / `device_bound`. |
| `POST /refresh` | `{refresh_token, device_id}` → pasangan token baru. Token lama masih berlaku 5 menit (masa tenggang). 401 `refresh_invalid`. |
| `POST /logout`, `GET /me`, `POST /change-password`, `GET /server-time` | `me` ditambah `employee_id`. Kode ganti sandi salah: 422 `wrong_password`. |
| Semua endpoint ber-token | 401 `unauthenticated` (token habis), `token_invalid` (token web), `device_unbound` (ikatan dilepas admin → login ulang). |
| `GET /today` | Sesuai mockup. `shift` = null bila libur / tanpa jadwal. Record `clock_in/clock_out` ditambah `id`, `by_supervisor`. |
| `GET /work-locations` | Hanya lokasi **aktif** dari regu karyawan. |
| `POST /attendance-events` | `device_time` tanpa offset dibaca sebagai WIB; absen offline dengan jam HP lebih dari 5 menit setelah waktu server ditolak `invalid`. Jawaban accepted ditambah `work_date` dan `flags`. Kode tolak: `already_recorded`, `period_locked`, `outside_window`, `no_schedule`, `integrity_failed`, `not_allowed`, `invalid`. |
| `GET /attendance-history?month=`, `/attendance-history/{date}` | Sesuai mockup. `summary` ditambah `late_minutes`. Event ditambah `id, is_field_duty, mood`. 404 `not_found`. |
| `GET /schedules?from=&to=` (juga `today.shift`) | `checkin_close` = batas jendela absen masuk yang sebenarnya (selesai shift); field baru `on_time_until` = batas tepat waktu (mulai + toleransi). Item ditambah `schedule_id`, `crosses_midnight`. Hari tanpa jadwal: `shift_code: null, shift_name: "Tanpa jadwal", is_off: true`. Maksimal 62 hari. |
| `GET /subordinates` | `meta` ditambah `per_page`. Item ditambah `registration_number`. 403 `not_supervisor`. |
| `POST/GET /subordinate-attendance-events` | Kode tolak tambahan: `not_subordinate`. Jawaban accepted ditambah `occurred_at`. GET ditambah `status`. |
| `GET /profile` | Sesuai mockup. |
| `GET /notifications`, **`POST /notifications/read`** `{ids?}` | Notifikasi dari server (pengajuan baru/keputusan/pengingat, slip terbit). Item ditambah `data`. |
| `GET /leave-summary` | **Berubah**: `{year, leave_days_used, permit_days_used, permit_hours_used, pending_days, by_type: [{name, days, hours}], permits_this_month, min_notice_days, attachment_max_mb}`. Tanpa `annual_*`. |
| `GET /leave-types` | Hanya yang aktif, tanpa `is_active`/`sort_order`. |
| `GET/POST /leave-requests`, `POST /leave-requests/{id}/cancel` | Server memakai `leave_type_id` (`type` nama hanya cadangan bila id kosong); `kind`/`all_day` diabaikan (diturunkan dari jenis). Item ditambah `number, leave_type_id, stage (status rinci), note_for_employee, field_duty`. Kode: `too_late` (cuti < H-3; izin > 7 hari ke belakang), `attachment_required`, `overlap`, `not_cancellable`, `not_allowed`. |
| `GET /leave-substitutes` | Rekan satu regu. |
| `GET/POST /overtimes` | Lembur tidak boleh tumpang tindih dengan shift terjadwal hari itu (422 `overlap_shift`). `summary` ditambah `approved_hours, week_hours`. `estimated_pay` dari skema upah (null bila belum ada). Item ditolak membawa `reject_reason`. Kode: `too_late` (> H+2), `overlap`. |
| `GET /approvals?status=`, `/approvals/{id}`, `POST /approvals/{id}/decision` | Tanpa `leave_balance_*`. Detail: `team_availability[{date, present, total}]`, `team_note`, `leave_accumulation`. Item ditambah `attachment_url`. `request.status` dilihat dari sisi atasan. Kode: `already_decided`, 403 `not_approver`. |
| `GET /approvals/{id}/attachments/{file}` | **Tambahan**: unduh lampiran. |
| `GET /payslips`, `/payslips/{period}`, **`/payslips/{period}/pdf`** | `pdf_url` terisi. List ditambah `offline_allowed` (bawaan false). |
| `GET /work-group`, `/assignment-history` | `work-group` = null bila bukan anggota regu. `week_pattern`: `'-'` = tanpa jadwal. |

**Yang harus diikuti aplikasi mobile:**
1. Header `X-Pending-Events: <jumlah>` di setiap request (opsional; login juga disimpan).
2. `leave-summary` bentuk baru (di atas).
3. `GET /mobile/leave-types` dan `leave_type_id` di POST leave-requests.
4. Kode error baru yang perlu ditampilkan: `outside_window`, `no_schedule`, `integrity_failed`, `not_subordinate`, `not_allowed`, `token_invalid`, `device_unbound`, `too_late`, `overlap`, `attachment_required`, `not_cancellable`, `already_decided`.
5. Status pengajuan karyawan tetap `pending|approved|rejected|cancelled`; `stage` membedakan `pending_supervisor` / `pending_hr`.
6. Absen dinas luar memakai `attendance_mode: field_duty` di `/attendance-events`. Lampiran surat tugas masih nama file saja.

## 6. Perbedaan dari dokumen / keputusan yang diambil sendiri

1. **Status `pending` untuk absen offline/oleh atasan di dalam area** tetap `pending`, sesuai usulan dokumen.
2. **Jendela absen:** masuk mulai (mulai shift − `checkin_window_before_minutes`) sampai selesai shift; lewat toleransi = terlambat. Pulang mulai dari jam mulai shift sampai (selesai + `checkout_window_after_minutes`). Di luar itu ditolak `outside_window`; tanpa jadwal ditolak `no_schedule`. Ini berarti **jadwal regu harus ada** (status Draf pun dipakai) sebelum karyawan bisa absen.
3. **Regu tanpa lokasi absen**: absen sendiri tetap diterima tetapi `is_valid=false`, alasan "regu belum punya lokasi absen", tanda `outside_area`.
4. **Relasi atasan** dibaca dari `assignment_supervisors` (tautannya tidak berriwayat); yang dicek per tanggal kejadian adalah masa berlaku penugasan, dan penugasan perantara yang sudah berakhir dilewati (naik satu level). Daftar `/mobile/approvals` hanya mengambil calon dari bawahan *hari ini*, lalu memeriksa wewenang per tanggal pengajuan.
5. **Status absen dinas luar**: `is_valid=true` saat diterima, ditandai `field_duty` + tinjauan `awaiting_supervisor`, dan **belum masuk `attendance_days`** sampai diverifikasi Admin SDM. Ditolak → `needs_correction`.
6. **Log mentah `attendance_events` tetap tidak pernah diubah**: status tinjauan disimpan di tabel terpisah `attendance_event_reviews` (bukan kolom di baris absen).
7. **Sumber absensi baru `supervisor`** (prioritas sama dengan `mobile`). Verifikasi izin/cuti menulis dengan sumber `manual`, jadi menimpa absen mobile hari itu.
8. **Kerahasiaan curhat anonim**: selain tanpa `employee_id`/`attendance_event_id`/`received_at`, id-nya UUID acak (bukan berurutan waktu) dan tabel tanpa `created_at`, supaya tidak bisa dicocokkan dengan absen.
9. **Akumulasi izin/cuti** dihitung dari pengajuan yang **disetujui** per tanggal mulai; `pending_days` dari yang masih menunggu.
10. **Notifikasi** disimpan di tabel `mobile_notifications` dan ditarik aplikasi; setiap baris baru juga dikirim sebagai push FCM (lihat bagian 8).
11. **Perkiraan upah lembur** memakai rumus Lembur DW (`DwPay`, tarif = gaji pokok ÷ pembagi, pengali jam pertama/berikutnya).
12. **Payslip**: slip terbit dari potret Daftar Upah (`payroll_snapshot_rows`) saat periode dikunci (bila `payslip_auto_publish`), dan **ditarik saat kunci dibuka**.
13. Admin Sub Unit **tidak boleh membantu (reset/lepas/cabut) akun yang berperan web**, demi keamanan.
14. Rute `/dashboard/mobile-summary` dijaga `can:dashboard.lihat` di route, ditambah pemeriksaan di controller (`absen-bertanda.tinjau` atau `akun-mobile.lihat`), karena middleware `can:` tidak bisa "salah satu".

## 7. Hal yang perlu diperhatikan sebelum rilis

- Jalankan `php artisan migrate`. Sebelumnya sebaiknya cek nilai pengenal yang bentrok antar-akun (email vs NIK vs No. Registrasi); migrasi tidak memeriksanya.
- Cron baru: `hr:anonymize-wellbeing-notes` (01:30) dan `hr:remind-supervisors` (07:00); scheduler yang sudah ada cukup.
- `config/hr.php`: `timezone` (bawaan Asia/Jakarta) dan `mobile.*` (umur token, masa tenggang) bisa diatur lewat env.
- Belum ada: verifikasi Play Integrity (P1), unggah lampiran surat tugas dinas luar.
- Push FCM: lihat bagian 8 (cron tiap menit, `.env` FCM, file service account).

## 8. Push notification FCM (29 Nov 2026)

Keputusan pemilik: token disimpan di perangkat TERIKAT (satu HP = satu token), pengiriman lewat antrean, tanpa paket
composer tambahan (JWT service account ditandatangani openssl, token akses di-cache ± 55 menit).

**Kontrak aplikasi**

- `POST /mobile/devices/push-token { token (≤ 512), platform: android|ios }` → 204. Token disimpan di perangkat milik
  token login yang dipakai. Token yang sama di perangkat akun lain dikosongkan (HP dipakai bergantian).
- `DELETE /mobile/devices/push-token { token }` → 204 (tidak ada = tetap 204). Logout juga mengosongkan token perangkat
  itu; lepas ikatan HP otomatis menghentikan push karena push hanya ke perangkat yang masih terikat.
- Setiap baris `mobile_notifications` baru → job `App\Jobs\SendMobilePush` (antrean, 3 kali percobaan, jeda 30 / 120
  detik) → FCM HTTP v1: `notification { title, body }`, `data { type, id, route }` (semua teks), `android { priority: high,
  notification.channel_id: "server_notice" }`. `id` = id notifikasi; `route` = `/payslips` untuk `payslip_published`,
  selain itu `/notifications`.
- Peran admin dicabut → pesan data saja `{ type: "role_revoked", id: "", route: "" }`.
- Token yang dibalas `UNREGISTERED` / `NOT_FOUND` / `INVALID_ARGUMENT` dihapus. Akun nonaktif / tanpa token / FCM belum
  dikonfigurasi = dilewati (notifikasi tetap ada di `/mobile/notifications`).

**Deploy (shared hosting cPanel, tanpa Supervisor)**

1. Cron tiap menit: `* * * * * cd /home/USER/path/ke/api && /path/php-8.4 artisan schedule:run >> /dev/null 2>&1`.
   Scheduler menjalankan `queue:work --stop-when-empty --max-time=50 --tries=3` tiap menit, jadi push tertunda ± 1 menit.
2. `.env`: `QUEUE_CONNECTION=database`, `FCM_PROJECT_ID=mestakara-hr`, `FCM_CREDENTIALS=/home/USER/path/ke/api/storage/app/private/firebase.json`.
3. File service account dari Firebase Console (Project settings → Service accounts → Generate new private key) diunggah
   ke `storage/app/private/` (bukan `public_html`), izin 600, TIDAK di-commit.
4. Cek ke hosting: cron per menit diizinkan, batas waktu proses CLI ≥ 60 detik, koneksi keluar HTTPS ke
   `oauth2.googleapis.com` & `fcm.googleapis.com`, ekstensi `openssl` aktif.
5. Push gagal permanen: `php artisan queue:failed`, kirim ulang `php artisan queue:retry all`.

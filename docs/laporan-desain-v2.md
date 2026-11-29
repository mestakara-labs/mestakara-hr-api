# Laporan Backend: Web Admin Desain v2 — Kontrak API Final

Tanggal: 23 November 2026 · Cabang: `feat/mobile-support` (repo api, belum di-push)
Acuan: `web/docs/prompt-backend-desain-v2.md` (versi 23 Nov, termasuk pembaruan "alasan absen manual = teks bebas").

## 1. Ringkasan & commit

| Commit | Bagian |
|---|---|
| `4c44804` | G — `GET /attendance-locations/{id}`, statistik & tinjauan lokasi |
| `4f29985` | A + I — bentuk `employee` seragam, ringkasan & ekspor Akun & Perangkat, slip |
| `4ca1f1a` | E1 — Rekap Daftar Hadir, ability baru, tabel absen manual |
| `d6bd6a5` | E3 — absen manual oleh admin |
| `b33ce70` | E2 — tab Mood & Curhat |
| `7ec48e0` | F — riwayat absensi & upah per karyawan |
| `79030cb` | B — Approval Izin/Cuti |
| `560c8f3` | C — Approval Lembur |
| `180c215` | D — Rekap Lembur |
| (commit terakhir) | Peran "Admin SDM" → "Superadmin" + laporan ini |

H (Unggah Lembur) tidak butuh perubahan: `GET /attendance-imports/template?type=lembur_reguler|lembur_dw` sudah ada.

Migrasi baru (sudah dijalankan di database lokal 23 Nov): `attendance_locations.updated_by`, tabel `manual_attendances`,
kolom approval lembur di `self_service_requests`, dan ganti nilai peran di `users.role` & `audit_logs.role`.

## 2. Keputusan pemilik yang diterapkan

1. **Nilai `role` berganti**: `"Admin SDM"` → **`"Superadmin"`** di `/login`, `/me`, `/admin-accounts` (termasuk isian `role` saat
   membuat/mengubah akun), `/audit-logs`, `last_editor` / `updated_by.role`. `"Admin Sub Unit"` tetap. Pesan error web yang
   menyebut peran ikut berganti (mis. "Superadmin aktif terakhir tidak boleh dihapus"). **Pesan & notifikasi API mobile tidak
   diubah** (masih "Hubungi Admin SDM").
2. `rekap-hadir.lihat` = ability sendiri (tidak digabung dengan `absen-bertanda.tinjau`).
3. Alasan absen manual = teks bebas `reason` (5–500 karakter); tidak ada `reason_code`.
4. Ambang lokasi & versi aplikasi = pengaturan backend (`config/hr.php`, bisa diubah lewat `.env`):
   `HR_LOCATION_REVIEW_OUTSIDE_RATE=2`, `HR_LOCATION_REVIEW_UNUSED_DAYS=30`, `HR_LOCATION_REVIEW_ACCURACY_M=50`,
   `HR_MOBILE_MIN_APP_VERSION=1.0.3`. Toleransi terlambat memakai `late_tolerance_minutes` di master Shift (bawaan 10).

## 3. Hak akses

| Ability | Superadmin | Admin Sub Unit | Route |
|---|---|---|---|
| `lembur.approval` | ✓ | – | `/overtime-requests*` |
| `lembur.sesuaikan` | ✓ | – | approve dengan jam berbeda (dicek di controller, 403) |
| `lembur.rekap` | ✓ | ✓ (sub unitnya) | `/overtime-recap*` |
| `absen-manual.kelola` | ✓ | ✓ (sub unitnya) | `/manual-attendances*` |
| `rekap-hadir.lihat` | ✓ | ✓ (sub unitnya pada tanggal) | `/attendance-records*`, `/employees/{id}/attendance-calendar`, `/employees/{id}/attendance-records*` |

Riwayat upah `/employees/{id}/payroll-history*` memakai `karyawan.lihat`; angka rupiah `null` tanpa `upah.kelola`.
Rekap Lembur menampilkan biaya juga ke Admin Sub Unit (keputusan lama: angka upah di dashboard boleh untuk Admin Sub Unit).

## 4. Pola bersama (Bagian A)

`employee` = `{ id, name, photo_url, nik, registration_number, employment_status, position_title, division_name,
sub_unit: {id, name} | null, placement_object_name, work_group_name }`, diambil **pada tanggal data**. Dipakai di:
Approval Izin/Cuti, Approval Lembur, Rekap Lembur, Rekap Daftar Hadir, Mood & Curhat, absen manual, Slip, Akun & Perangkat.
Bentuk lama tetap ikut di beberapa tempat: Akun & Perangkat (`active_status`, `sub_unit_name`), Slip (`position_title` &
`sub_unit_name` dari potret Daftar Upah, `payroll_group_name`, `published_at`).

Error: 401 tanpa token, 403 `"Anda tidak memiliki akses ke data ini."` (ability / sub unit lain), 404, 422
`{ message, errors: { field: [pesan] } }`.

## 5. Endpoint per bagian

### B. Approval Izin/Cuti (`pengajuan.verifikasi`)
- `GET /leave-requests` — `type` hanya `permit|leave|field_duty` (`overtime` → 422). Query tambahan: `date_from`,
  `date_to` (pengajuan yang tanggalnya beririsan), `employment_status`, `division_id`, `work_group_id`, `placement_object_id`;
  `period` tetap diterima. `meta.counts.by_type` tanpa `overtime`.
- `GET /leave-requests/summary` — field lama + `flow: { submitted, pending_supervisor, pending_hr, approved, rejected }`
  (tanpa yang dibatalkan, rentang = `date_from/date_to` atau `period`). Angka lama tidak lagi menghitung lembur.
- `POST /leave-requests/verify-bulk` → `{ approved: [{ id }], verified: [id] (lama), failed: [{ id, message }] }`.
- Timeline langkah ke-3 = "Verifikasi Superadmin".
- Tambahan B (24 Nov):
  - Item daftar: `submitted_at` (ISO +07:00) dan `duration: { days, hours }`. `days` = nilai yang tercatat saat diajukan
    (hari kerja menurut jadwal untuk jenis berunit hari kerja; jenis berunit hari kalender tetap hari kalender). Izin per jam
    → `{ days: 0, hours: N }`.
  - Saringan banyak nilai (`x[]=` atau `x=a,b`): `type[]`, `status[]`, `position_title[]`, `sub_unit_ids[]`,
    `placement_object_name[]`, `work_group_name[]`, `supervisor_name[]` (nama di kolom Atasan: pengambil keputusan, atau
    atasan langsung bila belum diputuskan), `supervisor_decision[]` (`approved|rejected|pending`). Dinilai pada tanggal mulai.
  - `sort` = `employee|start_date|submitted_at` (`-` turun), bawaan `-submitted_at`, semua status.
  - `summary.flow` tambah `pending_supervisor_overdue`, `rejected_by_supervisor`, `rejected_by_hr` (dalam rentang) dan
    `avg_process_days` (1 desimal, pengajuan yang keputusan akhirnya dalam rentang; `null` bila tidak ada).
  - `GET /leave-requests/export` — Excel 18 kolom (Karyawan, NIK, No. Registrasi, Status Karyawan, Jabatan, Subunit,
    Objek Penempatan, Regu, Jenis, Rincian, Tanggal Mulai, Tanggal Selesai, Durasi, Diajukan, Atasan, Keputusan Atasan,
    Lampiran, Status). Saringan & sort sama dengan daftar. File "Approval Izin Cuti YYYY-MM-DD sd YYYY-MM-DD.xlsx".

### C. Approval Lembur (`lembur.approval`)
- `GET /overtime-requests?date_from&date_to&status(pending_supervisor|pending_hr|approved|rejected)&search&sub_unit_id&employment_status&division_id&work_group_id&placement_object_id&sort(date|-date|employee|-employee)&page&per_page`
  Item: `{ id, number, employee, date, requested: {start, end, duration_minutes}, approved: {...} | null, clock_out_at,
  shift: {code, name, start, end} | null, hourly_rate, requested_cost, approved_cost, cost_difference, reason,
  supervisor: {name, decision, decided_at} | null, status, is_adjusted }`.
- `GET /overtime-requests/summary` — `by_status.{status}: {count, minutes, estimated_cost}` (disetujui = biaya disetujui;
  ditolak = 0) dan `approved_cost_by: { sub_unit: [{id, name, minutes, cost, count}], employment_status: [{name, ...}],
  division: [{id: null, name, ...}], placement_object: { top (5), others_count, others_cost } }`, urut biaya tertinggi.
  Catatan: `id` bidang & objek penempatan masih `null` (identitas karyawan hanya memuat nama).
- `GET /overtime-requests/{id}` — item + `calculation: { requested, approved | null }` (masing-masing `{ base_salary,
  hourly_divisor, hourly_rate, first_hour: {hours, multiplier, amount}, next_hours: {...}, total_before_rounding, total }`),
  `timeline`, `adjustment: { reason, note_for_employee, adjusted_by: {id, name}, adjusted_at } | null`,
  `reject: { reason_code, reason } | null`.
- `POST /overtime-requests/{id}/calculate` `{ start, end }` → `{ duration_minutes (dibulatkan ke bawah per time_step_minutes),
  calculation, cost, cost_difference }`. 422: `end ≤ start`, `end` melewati absen pulang.
- `POST /overtime-requests/{id}/approve` `{ start?, end?, adjustment_reason?, note_for_employee? }` → detail. Jam berbeda =
  penyesuaian (403 tanpa `lembur.sesuaikan`; 422 tanpa `adjustment_reason`). 422: bukan `pending_hr`, periode dikunci, melewati
  absen pulang, melewati `max_hours_per_day` / `max_hours_per_week`. Efek: `OvertimeEntry` sumber `mobile` dengan jam
  disetujui, jam & biaya disimpan, notifikasi karyawan, audit `lembur` (`disetujui` / `disesuaikan`).
- `POST /overtime-requests/{id}/reject` `{ reason_code (not_needed|no_clock_out|too_late|other), reason, note_for_employee? }`
  → audit `lembur` `ditolak`.
- `POST /overtime-requests/approve-bulk` `{ ids }` → `{ approved: [{id, cost}], failed: [{id, message}], totals: {count, minutes, cost} }`.
- Biaya: `round(gaji_pokok ÷ hourly_divisor)` × jam dibayar, dibulatkan `rounding`; semua angka dari Pengaturan Lembur.
  Angka biaya `null` tanpa `upah.kelola`.
- Tambahan C (24 Nov):
  - Saringan banyak nilai (`x[]=` atau `x=a,b`): `status[]`, `employment_status[]`, `position_title[]`, `division_name[]`,
    `sub_unit_ids[]`, `placement_object_name[]`, `work_group_name[]`, `supervisor_name[]`, `supervisor_decision[]`
    (`approved|rejected|pending`); dinilai pada tanggal lembur. `search` = nama / NIK / No. Registrasi / nomor.
  - `sort` = `employee|date|approved_cost|submitted_at` (`-` turun), bawaan `-submitted_at`. `approved_cost` kosong (belum
    disetujui) selalu di bawah. Item tambah `submitted_at` (ISO +07:00).
  - `summary.adjusted: { count, minutes_diff, cost_diff }` — lembur disetujui yang disesuaikan (saringan sama dengan ringkasan);
    selisih = disetujui − diajukan. `cost_diff` null tanpa `upah.kelola`.
  - `POST /overtime-requests/reject-bulk` `{ ids, reason_code, reason, note_for_employee? }` → `{ rejected: [{id}], failed:
    [{id, message}] }`, aturan & audit sama dengan tolak satuan.
  - `GET /overtime-requests/export` — Excel 26 kolom: Karyawan, NIK, No. Registrasi, Status Karyawan, Jabatan, Bidang, Subunit,
    Objek Penempatan, Regu, Tanggal, Diajukan, Mulai/Selesai/Durasi Diajukan (menit), Mulai/Selesai/Durasi Disetujui (menit),
    Absen Pulang, Tarif Dasar/Jam, Biaya Diajukan, Biaya Disetujui, Selisih, Alasan Lembur, Atasan, Keputusan Atasan, Status.
    Biaya kosong tanpa `upah.kelola`. File "Approval Lembur YYYY-MM-DD sd YYYY-MM-DD.xlsx".

### D. Rekap Lembur (`lembur.rekap`) — hanya lembur disetujui
- `GET /overtime-recap?date_from&date_to&(query umum)&sort(employee|total_cost|approved_minutes|overtime_count, "-" turun)`
  (bawaan bulan berjalan). Item: `{ employee, overtime_count, overtime_dates, requested_minutes, approved_minutes,
  difference_minutes, hourly_rate, total_cost, payroll_status: included|not_included|locked }`; `meta.totals`.
- `GET /overtime-recap/summary` → `{ total_minutes, total_cost, employees_count, previous_period: { date_from, date_to,
  total_minutes, total_cost, change_rate (persen, null bila sebelumnya 0) }, cost_by_sub_unit, cost_by_week: [{week_start,
  week_end, cost, minutes}] }` (minggu Senin–Minggu, dipotong ke rentang).
- `GET /overtime-recap/{employee}` → `{ employee, items: [{ id, date, requested, approved, calculation, cost, approved_by: {name},
  approved_at, is_adjusted }], pending: { count, minutes } }`.
- `GET /overtime-recap/export?format=xlsx|pdf&layout=per_employee|per_date` → file
  "Rekap Lembur YYYY-MM-DD sd YYYY-MM-DD.xlsx|pdf".
- Tambahan D (24 Nov):
  - Bawaan `sort=-total_cost`. Item tambah `payroll_period` ("YYYY-MM", bulan tanggal lembur terakhir).
  - Saringan banyak nilai (`x[]=` atau `x=a,b`): `employment_status[]` (satu nilai = filter halaman), `position_title[]`,
    `division_name[]`, `sub_unit_ids[]`, `placement_object_name[]`, `work_group_name[]`, `payroll_status[]`
    (`included|not_included|locked`; `meta.totals` ikut tersaring). Dinilai pada tanggal lembur.
  - `summary` tambah `requested_minutes`, `overtime_count`, `cost_by_employment_status: [{name, cost, minutes, count}]`
    (urut biaya, termasuk status berbiaya 0 yang punya karyawan aktif), `employees: { active_total, once, twice, three_plus,
    longest_minutes }`. `active_total` = karyawan (bukan "Belum Aktif") yang punya penugasan beririsan dengan rentang dalam
    cakupan sub unit / status karyawan / bidang.
  - `previous_period` = tanggal yang sama di bulan sebelumnya (1–22 Nov → 1–22 Okt; 31 Mar → 28/29 Feb) + `employees_count`,
    `overtime_count`.
  - `GET /overtime-recap/{employee}`: item tambah `shift: {code, name, start, end} | null`, `clock_out_at`, `supervisor: {name} |
    null` (atasan yang menyetujui); tambah `summary: { overtime_count, requested_minutes, approved_minutes, total_cost,
    requested_count }` (`requested_count` = semua pengajuan lembur di rentang, termasuk menunggu/ditolak).
  - `GET /overtime-recap/export` tambah `include_summary=1`: Excel = lembar "Ringkasan per Subunit" & "Ringkasan per Status
    Karyawan"; PDF = tabel ringkasan di bawah tabel utama.
  - `GET /overtime-recap/{employee}/export?date_from&date_to&format=pdf|xlsx` (bawaan pdf) — rincian per tanggal + baris total.
    File "Rekap Lembur {nama} YYYY-MM-DD sd YYYY-MM-DD.pdf|xlsx".

### E1. Rekap Daftar Hadir (`rekap-hadir.lihat`)
- `GET /attendance-records` — `date_from`, `date_to` wajib (maks. 92 hari). Baris = semua `attendance_days` + jadwal kerja yang
  sudah lewat tanpa absen (tidak hadir). Saringan kolom boleh `x[]=` atau `x=a,b`: `position_title[]`, `sub_unit_ids[]`
  (sub unit lain = 403 untuk Admin Sub Unit), `placement_object_name[]`, `work_group_name[]`, `placement_object_id[]`, `mode[]`,
  `clock_in_note[]`, `clock_out_note[]`, `flags[]`, `recorded_by[]`, `review_status[]`. `sort` = `employee|date|clockInDistance|
  clockOutDistance` (`-` turun; nama snake_case lama tetap diterima). `review` = `{ status, events: [{ id, status }],
  flagged_event_ids (lama) }`. Item sesuai kontrak; tambahan:
  `id` = id `attendance_days` (atau `"{employee_id}|{date}"` untuk hari tidak hadir), `attendance_code` null untuk tidak hadir,
  `clock_in.note.code = absent` untuk tidak hadir. `distance_m/accuracy_m/inside_area` null untuk absen oleh atasan, dinas luar,
  manual, dan unggah Excel.
- `GET /attendance-records/summary` — sesuai kontrak. Kode `DW` dihitung hadir; `L` tidak dihitung hari kerja.
  `needs_review` dihitung dari absen bertanda yang belum ditinjau (`pending` / `awaiting_supervisor`).
- `GET /attendance-records/export` — file "Rekap Daftar Hadir YYYY-MM-DD sd YYYY-MM-DD.xlsx", 23 kolom.

### E2. Mood & Curhat (`mood.lihat`)
- `/wellbeing/summary` & `/wellbeing/notes` menerima `date_from`, `date_to`, `sub_unit_id`, `work_group_id` (+ `from/to` lama).
- Ringkasan: field lama + `mood_coverage`, `mood_distribution`, `notes` (+ `new, read, follow_up, done`), `follow_up`,
  `by_day`; item `by_work_group` ditambah `id, name, tired_stressed_rate` (bentuk lama tetap).
- Item curhat: `employee` bentuk A; anonim → `employee: null`; selalu ada `sub_unit_name`. Saringan regu tidak memuat curhat anonim.
- Saringan `status`, `mood`, `tag`, `anonymous` (1 = anonim, 0 = bernama) menerima banyak nilai: `x[]=a&x[]=b` atau `x=a,b`
  (salah satu cocok); satu nilai seperti sebelumnya tetap berlaku. Berlaku juga untuk `/wellbeing/summary`.

### E3. Absen manual (`absen-manual.kelola`)
- `GET /manual-attendances/context`, `GET /manual-attendances/group-preview` — sesuai kontrak. `skip_reason`:
  `period_locked | outside_sub_unit | on_leave | already_complete`.
- `POST /manual-attendances` (multipart) — `reason` wajib (5–500), `note` opsional, `attachment` jpg/png/pdf ≤ 2 MB.
  201 bila ada yang dibuat, 200 bila semua dilewati. 422: tanggal masa depan, periode dikunci, karyawan di luar sub unit
  (per karyawan); per regu → masuk `failed`. Jam aplikasi yang sudah ada tidak ditimpa.
- `GET /manual-attendances/{id}` — sesuai kontrak (`reason`, `attachment.url` = `/api/manual-attendances/{id}/attachment`,
  `created_by` / `cancelled_by` = `{id, name}`).
- `GET /manual-attendances/{id}/attachment` — file lampiran.
- `POST /manual-attendances/{id}/cancel` `{ reason }` (5–500) — 422 bila sudah dibatalkan / periode dikunci.
- Audit: entitas `absen-manual`, aksi `dibuat` / `dibatalkan`.

### F. Riwayat per karyawan
- `GET /employees/{id}/attendance-calendar?month=YYYY-MM` — `has_attendance_feature` = karyawan berupah harian (Casual / DW).
- `GET /employees/{id}/attendance-records?date_from&date_to` (maks. 92 hari) — `{ summary, items }` (baris E1 tanpa `employee`).
  `summary.overtime_minutes` = jumlah menit lembur tercatat dalam rentang.
- `GET /employees/{id}/attendance-records/export?date_from&date_to` (maks. 92 hari) — Excel "Daftar Kehadiran", 23 kolom
  sama dengan ekspor Rekap Daftar Hadir.
- `GET /employees/{id}/attendance-records/{date}` — detail; 404 bila tidak ada absen. Ada juga `clock_in.time`; `mood` =
  `{ clock_in, clock_out }`. Isi curhat tidak ikut.
- `GET /employees/{id}/payroll-history?month_from&month_to` (bawaan 12 bulan terakhir, maks. 24) — item terbaru dulu, ada
  `present_days`; bulan belum dikunci `status: draft` (dihitung sekarang).
- `GET /employees/{id}/payroll-history/trend?year=`, `GET /employees/{id}/payroll-history/{period}` (404 bila tidak ada di
  Daftar Upah). Rincian menambah `status`, `gross_pay`, `total_deductions`, `warnings`.

- Tambahan F2 (24 Nov, Detail Upah Karyawan):
  - `payroll-history`: `employee` tambah `base_salary`, `daily_rate` (null tanpa `upah.kelola`), `work_days` (HKE),
    `cost_center_code`, `bank.account_holder` (`sub_unit` sudah ada dari bentuk Bagian A). Data diambil dari baris bulan
    terakhir, dilengkapi periode dikunci terakhir. Item tambah `base_pay`, `overtime_minutes` (reguler + DW dari tabel lembur),
    `allowance` (operasional & jabatan + insentif/premi), `meal_allowance`. `summary` tambah `total_overtime_minutes`,
    `total_present_days`.
  - `payroll-history/{period}`: tiap baris `earnings`/`deductions` punya `note` (null bila tidak ada): Gaji Upah harian
    "21 hari × Rp200.000" (tanpa rupiah bila tanpa `upah.kelola`: "21 hari"), bulanan terpotong "aktif 20 dari 31 hari";
    Lembur "3 jam" / "2,5 jam"; Uang Makan "21 hari K × Rp15.000". `wage_info` tambah `active_days`, `calendar_days`; tambah
    `locked_at` (ISO +07:00, null bila draf), `payroll_group_name`, `cost_center_code`, `bank: { name, account_masked,
    account_holder }`.
  - `GET /employees/{id}/payroll-history/export?month_from&month_to&format=xlsx` (`karyawan.lihat` + `upah.kelola`; bawaan 12
    bulan terakhir, maks. 24) — kolom Periode, K, HKE, Gaji Upah, Lembur, Lembur (jam), Tunjangan, Uang Makan, Jumlah,
    Potongan, Diterima, Status + baris Total. File "Riwayat Upah {nama} YYYY-MM sd YYYY-MM.xlsx".

### G. Lokasi Absen
- `GET /attendance-locations/{id}` (`lokasi-absen.kelola`) — item + `recent_events`.
- Item daftar + `events_this_month, outside_area_this_month, needs_review, review_reasons, last_used_at, updated_at,
  updated_by` (nama pengubah terakhir). `unused_30_days` tidak dihitung untuk lokasi yang umurnya < 30 hari.
- `GET /attendance-locations/summary` — field lama + `by_sub_unit, work_groups, area, needs_review, review_thresholds`.

### I. Akun & Perangkat, Slip, audit
- `GET /mobile-accounts/summary` — field lama + `active_by_status, inactive_accounts, casual, devices, needs_help`.
  `active_by_status` = akun berstatus `active` (aktif DAN HP terikat) per status kepegawaian; label `null` = status kepegawaian
  belum diisi. Jumlahnya BUKAN `active_accounts` (field lama = semua akun aktif, termasuk yang belum pernah login).
- `GET /mobile-accounts/export` (`akun-mobile.lihat`, query sama dengan daftar) → "Akun & Perangkat - YYYY-MM-DD.xlsx".
- Tambahan I2 (24 Nov, tab Slip di Aplikasi):
  - `GET /payslips` — `status` banyak nilai (`status[]=` atau `status=a,b`; `published|opened|downloaded|no_account`) dan
    `per_page=all`.
  - `POST /payslips/{period}/notify` `{ employee_ids?: [] }` — dengan daftar: dikirim ke karyawan itu (meski sudah membuka);
    tanpa: semua yang belum membuka (lama). Balas `{ notified }`.
  - `GET /payslips/{period}/{employee}/pdf` (`layanan-mandiri.atur` + `upah.kelola`) — PDF slip yang sama dengan di aplikasi,
    "Slip Upah {nama} YYYY-MM.pdf". 404 bila slip belum terbit. Tidak mengubah status dibuka/diunduh karyawan.
- Entitas audit baru: `lembur` (disetujui, disesuaikan, ditolak), `absen-manual` (dibuat, dibatalkan). Nilai entitas & aksi
  mengikuti pola kode yang sudah ada (kebab-case bahasa Indonesia), bukan `absen_manual` / `approved` seperti di draf.

### L. Regu Kerja (anggota)
- `GET /work-groups` dan `GET /work-groups/{id}`: `members[].employee` tambah `employment_status` (status kepegawaian saat ini,
  null bila tidak ada).

### M. Nama URL API mengikuti nama fitur (26 Nov)
Selesai. Alamat lama sudah dihapus (404, tanpa pengalihan), dan web sudah memakai alamat baru. Action, middleware, nama
parameter, isi permintaan, dan isi jawaban tidak berubah. Semua sub-path ikut pindah (`/summary`, `/export`, `/preview`,
`/{id}/cancel`, dst.). Nama izin RBAC tidak berubah.

| Fitur | Lama | Baru |
|---|---|---|
| Approval Izin/Cuti | `/self-service-requests/*` | `/leave-requests/*` |
| Aturan Pengajuan | `/self-service-settings` | `/request-settings` (aturannya juga mencakup lembur & slip, bukan hanya cuti) |
| Penambahan Karyawan | `/employee-activations/*` | `/employee-additions/*` |
| Penonaktifan Karyawan | `/employee-terminations/*` | `/employee-deactivations/*` |
| Mutasi & Penempatan | `/transfers/*` | `/employee-transfers/*` |
| Jabatan Karyawan | `/position-assignments/*` | `/employee-positions/*` |
| Manajemen Role | `/users/*` | `/admin-accounts/*` (berpasangan dengan `/mobile-accounts`) |

Tetap:
- `/leave-recap`: berpasangan dengan `/overtime-recap`, dan tidak bertabrakan dengan `/leave-requests/{id}`.
- `/overtime-entries`: berisi baris lembur (tambah/ubah/hapus per baris). Unggah file lembur sudah memakai
  `/attendance-imports?type=lembur_*`.
- `/flagged-attendances`, `/overtime-dw/*`, `/wellbeing/*`, `/attendance-summaries`.

URL berkas di jawaban juga sudah memakai alamat baru: dokumen Penambahan/Penonaktifan, `decree_file_url` Jabatan, dokumen
Mutasi, lampiran pengajuan, dan dokumen di riwayat status karyawan.

### Bagian N: Rekap Lembur sama dengan lembur di Daftar Upah

Endpoint tetap (`/overtime-recap`, `/summary`, `/{employee}`, dan kedua ekspor). Yang berubah:

- Sumber rekap sekarang tabel `overtime_entries` pada rentang tanggal, dari semua sumber (`mobile`, `import_excel`,
  `manual`, `rekomendasi_sistem`). Ini baris yang sama dengan yang dibayar Daftar Upah. Entri yang berasal dari pengajuan
  (`self_service_requests.overtime_entry_id`) membawa jam diajukan, atasan, verifikator, dan tanda disesuaikan.
- Rupiah per karyawan, per bulan, per jenis (reguler / DW) diambil dari baris Daftar Upah bulan itu
  (`regular_overtime_pay` / `dw_overtime_pay`; potret bila periode dikunci). Jumlah itu dibagi ke baris lembur
  sebanding upah per tanggalnya. Rumusnya DwPay: menit satu tanggal dijumlahkan dulu, lalu beberapa baris pada tanggal
  yang sama dibagi menurut menit. Sisa pembulatan rupiah diberikan ke pecahan terbesar. Jadi untuk satu karyawan dan
  satu bulan penuh, `total_cost` rekap = `overtime_pay` Daftar Upah, dan menitnya sama.
  Rupiah satu baris tidak berubah karena saringan atau rentang tanggal.
- Karyawan yang tidak ada di Daftar Upah (bukan Casual / Daily Worker) tetap dihitung dengan rumus DwPay dan skema
  upah pada tanggal lembur.
- Baris tanpa pengajuan: `requested` = `approved` = jam entri; `approved_by`, `supervisor`, dan `approved_at` bernilai
  null; `is_adjusted` bernilai false.
- `calculation` diisi hanya bila rupiah baris persis tarif × pengali. Bila tidak (beberapa baris pada satu tanggal, atau
  potret dengan skema lama), nilainya null.
- Field baru per item di `/overtime-recap/{employee}`: `source` dan `overtime_type`. `id` sekarang id entri lembur.
  Ekspor per tanggal dan ekspor per karyawan mendapat kolom Jenis dan Sumber.
- `pending` dan `requested_count` tetap dihitung dari pengajuan.
- `payroll_status` per karyawan: `locked` bila semua bulannya dikunci, selain itu `included`. `not_included` tidak
  terjadi lagi, tetapi masih diterima sebagai saringan.
- Pengajuan disetujui yang tidak punya entri tidak bisa terjadi lewat aplikasi, karena persetujuan membuat entri dalam
  satu transaksi. Kemungkinannya hanya bila entri itu kemudian dihapus admin di Data Lembur (`overtime_entry_id` menjadi
  null). Pengajuan seperti itu tidak dibayar Daftar Upah, jadi tidak ikut rekap. Di data dev tidak ada.

### Bagian O: lembur kolektif dari aplikasi (28 Nov)

Keputusan pemilik: hanya Mandor / BRM-5 ke atas yang mengajukan lembur, untuk dirinya dan bawahannya. Satu dokumen tetap
satu karyawan; dokumen yang dikirim bersamaan berbagi `batch_id`. Yang memutuskan di tahap atasan adalah atasan langsung
pengaju, lalu Superadmin. Perubahan yang terlihat di web:

- Item dan detail `/overtime-requests` mendapat `batch_id` (data lama = id pengajuan), `submitted_by`
  `{ id, name, position_title }` (Mandor pengaju; data lama = karyawan itu), dan `approved_description` (null = sama dengan
  `reason`).
- `POST /overtime-requests/{id}/approve` menerima `description` (uraian disetujui). Uraian yang berbeda dari `reason`
  dihitung sebagai penyesuaian: butuh `lembur.sesuaikan` dan `adjustment_reason`, dicatat di log audit (`uraian`).
  Entri lembur yang dibuat memakai uraian disetujui.
- Baru: `POST /leave-requests/reject-bulk { ids, reason_code, reason, note_for_employee? }` → `{ rejected, failed }`.
- `/attendance-records/summary`: `by_sub_unit[]` dan `unit_total` mendapat `present`, `permit`, `sick`, `leave`.
- `/overtime-recap/summary`: `cost_by_sub_unit[]` mendapat `employees_count` dan `overtime_count`.
- Log audit: aksi baru `dilihat` dan `diunduh` (Rekap Upah dibuka / Daftar Upah PDF diunduh dari aplikasi).
- Absen manual dari panel admin aplikasi memakai `mode` = `mobile_admin` dan menyimpan `latitude`, `longitude`,
  `accuracy_m`.

### Bagian P: karyawan dikelola, akun role, Tetap & PKWT, jenis upah Bulanan (29 Nov)

Sumber: `web/docs/prompt-backend-role-dikelola.md`. Keputusan pemilik di luar draf:

- Akun web dan akun mobile adalah baris `users` yang sama. `DELETE /admin-accounts/{id}` = **cabut peran**: peran, sub unit,
  dan daftar karyawan dikelola dikosongkan, token web dicabut, akun mobile tetap jalan. Akun tanpa karyawan (akun awal
  seeder) tetap dihapus barisnya. Pesan: "Peran akun berhasil dicabut.".
- Aktifkan / nonaktifkan akun role tetap memengaruhi web DAN mobile.
- Akun Admin Sub Unit lama TIDAK diisi otomatis; `managed_employees.total` = 0 sampai Superadmin menyimpan daftar.
- Admin Sub Unit melihat data karyawan dikelola di SEMUA tanggal (tanpa cek penugasan per tanggal).
- Ditunda: skema upah Tetap & PKWT dan Tetap & PKWT di Daftar Upah.

**A. Karyawan dikelola** (semua `akun.kelola`)

- `GET /admin-accounts/employee-options` → `{ items: [{ employee, email, brm_level, has_mobile_account, admin_account_id }] }`.
  Hanya karyawan "Aktif", urut nama, tanpa halaman. `employee` = EmployeeIdentity hari ini; `email` = email akun mobile,
  atau email karyawan bila belum punya akun; `brm_level` = "BRM 3" | null; `has_mobile_account` = punya akun & aktif;
  `admin_account_id` = id akun bila sudah berperan.
- `GET /admin-accounts/{id}/managed-employees` → `{ employee_ids }`.
- `PUT /admin-accounts/{id}/managed-employees { employee_ids }` mengganti seluruh daftar → UserAccountResource. 422
  `errors.employee_ids`: "Pilih minimal satu karyawan yang dikelola." / "Hanya karyawan aktif yang bisa dikelola." /
  "Superadmin mengelola semua karyawan." (juga untuk GET). Perubahan dicatat di log audit (entitas `user`).
- UserAccountResource + `managed_employees { total, in_sub_unit, other_sub_units }` | null (Superadmin). `in_sub_unit` =
  sub unit jabatan utama hari ini sama dengan sub unit akun.
- Karyawan yang menjadi Nonaktif keluar dari semua daftar (tidak kembali saat aktif lagi). Mutasi tidak mengubah daftar.

**B. Akun role**

- `POST /admin-accounts { employee_id, role, sub_unit_id, managed_employee_ids }` → 201, `data.id` = id akun mobile yang
  diberi peran. `name`, `email`, `password` diabaikan. 422 `errors.employee_id`: "Karyawan belum punya akun mobile. Buat
  dulu di menu Akun & Perangkat." / "Karyawan ini sudah punya akun role" / "Akun mobile karyawan ini nonaktif. Aktifkan
  dulu di menu Akun & Perangkat." / "Karyawan sudah nonaktif". Admin Sub Unit: `errors.sub_unit_id` "Sub unit wajib dipilih
  untuk Admin Sub Unit", `errors.managed_employee_ids` (pesan sama dengan A). Superadmin: `sub_unit_id` dan
  `managed_employee_ids` diabaikan (tidak lagi 422).
- `PUT /admin-accounts/{id} { role, sub_unit_id }`. Ganti sub unit = daftar tetap. Admin Sub Unit → Superadmin = daftar
  dihapus. Superadmin → Admin Sub Unit = daftar diisi semua karyawan aktif yang punya jabatan berjalan di sub unit baru.
- `POST /login { login, password }` tidak berubah: `login` = email, NIK, No. Registrasi, atau username (tidak peka huruf
  besar/kecil), kata sandi = kata sandi akun mobile. Akun nonaktif = 403.

**C. Cakupan Admin Sub Unit = karyawan dikelola** (web dan `/mobile/admin/*`)

- Berlaku untuk semua data per karyawan: karyawan & penugasan, riwayat absensi/upah, daftar hadir & ringkasan, absen
  bertanda, absen manual, unggah absensi/lembur, data lembur, rekap lembur, dashboard & analitik, akun mobile, panel admin
  aplikasi (daftar & absenkan). Karyawan di luar daftar = 403 "Anda tidak memiliki akses ke data ini.".
- Tetap per sub unit akun: regu, jadwal, lokasi absen, dan riwayat batch unggahan.
- `GET /mobile/me`: `data.admin.managed_employees_count` (int; 0 = daftar belum diisi; null untuk Superadmin).
- Filter sub unit (`sub_unit_id`, `sub_unit_ids[]`, `filters[sub_unit][]`) pada data karyawan TIDAK lagi 403; hanya
  menyaring di dalam karyawan dikelola.
- `GET /dashboard/filter-options`: `sub_units` = sub unit akun + sub unit jabatan berjalan karyawan dikelola.
- Baris unggahan karyawan yang tidak dikelola: "Karyawan tidak termasuk karyawan yang Anda kelola" (`outside_sub_unit` =
  true, tidak menggagalkan unggahan). Penolakan Lembur DW untuk karyawan yang pindah sub unit di tengah periode dihapus.

**D. `employee_category = permanent_pkwt`** (Karyawan Tetap + Karyawan PKWT)

- Diterima di `/attendance-imports` (status, template, preview, impor) dan `/overtime-entries`, hanya untuk
  `lembur_reguler`. `daftar_hadir` → 422 "Karyawan Tetap & PKWT hanya untuk Lembur Reguler"; `lembur_dw` → 422 "Lembur DW
  hanya untuk karyawan Casual". Status unggahan: `sections` hanya `lembur_reguler`.
- Template: "Template Lembur Reguler Karyawan Tetap & PKWT - <Bulan Tahun>.xlsx", judul "LEMBUR REGULER KARYAWAN TETAP &
  PKWT — ...". Kolom sama dengan Lembur Reguler, kecuali kolom B (D1, 30 Nov):
  - Kolom B berjudul **"NIK"** dan berisi NIK (sel teks, nol di depan tetap). Sheet "Data Karyawan" & Rekap juga memakai
    NIK; karyawan tanpa NIK tidak dimuat.
  - Preview / impor mencocokkan baris lewat NIK. Error per baris dengan `column: "NIK"`: "NIK wajib diisi",
    "NIK <nilai> tidak ditemukan", NIK karyawan kategori lain → "<Kategori> — unggah di tab <Kategori>".
  - Setiap baris hasil preview (semua kategori) membawa `nik` dan `registration_number` milik karyawan yang cocok.
- Pesan kategori salah: "Kategori karyawan harus Casual, Daily Worker, atau Tetap & PKWT". Ekspor Daftar Upah tetap hanya
  `casual|daily_worker` ("Kategori karyawan harus Casual atau Daily Worker").
- `/attendance-summaries` menerima `permanent_pkwt` (D1, pilihan karyawan Tambah Lembur): `codes` semua 0, `blank_days` 0,
  `conflict_count` 0, `warnings` [], total lembur tetap terisi. Setiap item (semua kategori) membawa `nik`.
- Baris lembur membawa `employee.employment_status` dan `employee.nik` (semua kategori). Rekap lembur: `cost` per baris
  dan `total_cost` per karyawan = null untuk Tetap & PKWT.
- Tetap & PKWT tidak punya daftar hadir: peringatan "Tanggal ini belum berkode di daftar hadir" tidak muncul untuk lembur
  mereka (`warnings` overtime-entries & preview/impor). Casual & Daily Worker tetap.

**E. Jenis upah dan ekspor**

- `wage_type` "Flat Bulanan" → "Bulanan" (data lama dimigrasi, termasuk potret Daftar Upah terkunci). Impor skema upah
  tetap menerima "Flat Bulanan". Pesan: "Jenis Upah harus Harian atau Bulanan".
- `GET /payroll/export` menerima `employment_statuses[]` ("Karyawan Casual", "Karyawan Daily Worker"; minimal satu).
  `employee_category` lama dipakai hanya bila `employment_statuses[]` kosong. 422 `errors.employment_statuses`: "Pilih
  minimal satu status karyawan"; nilai lain: "Status karyawan harus Karyawan Casual atau Karyawan Daily Worker".
- Nama file: "Daftar Upah Karyawan Casual & Daily Worker - 3 Kelompok - Oktober 2026 (DRAF).xlsx". `spkl_all` / `spkl_dw`
  hanya berisi karyawan Casual (nama file "Karyawan Casual"); tanpa Casual = 422 `errors.document` "Lembur DW hanya untuk
  karyawan Casual".

## 6. Catatan terbuka

- Endpoint lama `POST /leave-requests/{id}/verify` masih bisa memverifikasi lembur (tanpa jam disetujui / biaya).
  Front end sebaiknya memakai `/overtime-requests/{id}/approve`.
- Penyesuaian lembur yang melewati tengah malam belum didukung (jam selesai harus setelah jam mulai).
- Absen manual bersumber `manual` mengalahkan absen aplikasi berikutnya pada hari yang sama (aturan prioritas lama).
  Bila karyawan absen pulang lewat aplikasi setelah admin mengisi absen masuk, jam pulang itu tidak otomatis masuk.

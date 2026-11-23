<?php

/**
 * Pengaturan khusus aplikasi HR Mestakara.
 * Dibaca dengan config('hr.<nama>'), mis. config('hr.unit_name').
 */
return [

    // Nama unit yang tampil di data user login (UserResource.unit_name).
    'unit_name' => env('HR_UNIT_NAME', 'Unit Agrowisata'),

    // Disk Laravel tempat file unggahan disimpan (lihat config/filesystems.php).
    'file_disk' => env('HR_FILE_DISK', 'local'),

    // Awalan alamat file yang dikirim ke front end (mis. photo_url, certificate_file_url).
    // Browser membuka file lewat route handler Next.js (/api/...), yang meneruskannya ke backend
    // dengan token login — jadi alamatnya memakai awalan front end, bukan alamat backend.
    'file_url_prefix' => env('HR_FILE_URL_PREFIX', '/api'),

    // Jumlah proses PHP yang merender bagian-bagian PDF besar BERSAMAAN (ekspor Daftar Upah / Payroll / SPKL).
    // "auto" = setengah jumlah inti CPU server (minimal 1, maksimal 4); angka = jumlah tetap; 1 = berurutan tanpa proses
    // tambahan. Hosting bersama (cPanel / CloudLinux) membatasi proses & memori per akun: pakai 1 atau 2 di sana.
    // Kalau proses gagal / dimatikan server, PDF otomatis dirender ulang berurutan (lihat PdfRenderer).
    'pdf_processes' => env('HR_PDF_PROCESSES', 'auto'),

    // Program PHP CLI untuk proses render PDF. Kosong = dicari otomatis (isi kalau server memakai php-fpm / php-cgi).
    'php_binary' => env('HR_PHP_BINARY'),

    // Zona waktu jam dinding unit (WIB). Jam absen & jadwal disimpan sebagai jam dinding zona ini (tanpa zona);
    // API mobile mengirim & menerima waktu ISO 8601 dengan offset zona ini, mis. 2026-11-03T07:52:18+07:00.
    'timezone' => env('HR_TIMEZONE', 'Asia/Jakarta'),

    // Aplikasi mobile (PRD 4.1 & 7.5).
    'mobile' => [
        'access_token_minutes' => (int) env('HR_MOBILE_ACCESS_MINUTES', 60),
        'refresh_token_days' => (int) env('HR_MOBILE_REFRESH_DAYS', 30),
        // Refresh token lama tetap berlaku selama ini setelah diganti (respons hilang karena sinyal buruk).
        'refresh_grace_minutes' => (int) env('HR_MOBILE_REFRESH_GRACE_MINUTES', 5),
        // Versi aplikasi minimum; HP dengan app_version lebih rendah dihitung "aplikasi usang" di ringkasan Akun & Perangkat.
        'min_app_version' => env('HR_MOBILE_MIN_APP_VERSION', '1.0.3'),
        // Toleransi terlambat / pulang cepat (menit) untuk keterangan Rekap Daftar Hadir.
        'late_tolerance_minutes' => (int) env('HR_MOBILE_LATE_TOLERANCE_MINUTES', 10),
    ],

    // Ambang "Lokasi Perlu Ditinjau" (keputusan pemilik 23 Nov 2026). Hanya lokasi aktif yang bisa perlu ditinjau.
    'location_review' => [
        // Absen di luar area bulan ini lebih dari (persen).
        'outside_rate' => (float) env('HR_LOCATION_REVIEW_OUTSIDE_RATE', 2),
        // Tidak dipakai absen selama (hari).
        'unused_days' => (int) env('HR_LOCATION_REVIEW_UNUSED_DAYS', 30),
        // Rata-rata akurasi GPS bulan ini lebih buruk dari (meter).
        'accuracy_m' => (int) env('HR_LOCATION_REVIEW_ACCURACY_M', 50),
    ],

];

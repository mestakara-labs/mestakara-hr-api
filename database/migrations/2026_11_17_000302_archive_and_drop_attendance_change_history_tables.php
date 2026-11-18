<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Absensi & lembur hanya menyimpan data TERAKHIR (keputusan pemilik produk 17-11-2026): riwayat perubahan dihapus.
 *
 * Sebelum dihapus, isi setiap tabel riwayat yang TIDAK kosong DIEKSPOR ke CSV di disk "local":
 *   storage/app/private/arsip-riwayat-absensi/<tabel>-<YYYYmmdd-HHiiss>.csv
 * Simpan / cadangkan file itu; down() hanya membuat ulang tabel KOSONG (isinya tidak dikembalikan).
 */
return new class extends Migration
{
    /** Urutan hapus: tabel detail dulu (foreign key ke tabel induknya). */
    private const TABLES = ['attendance_day_change_items', 'attendance_day_changes', 'overtime_entry_change_items', 'overtime_entry_changes'];

    public const ARCHIVE_FOLDER = 'arsip-riwayat-absensi';

    public function up(): void
    {
        $stamp = now()->format('Ymd-His');
        foreach (self::TABLES as $table) {
            $this->archive($table, self::ARCHIVE_FOLDER."/{$table}-{$stamp}.csv");
        }

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function down(): void
    {
        Schema::create('attendance_day_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('attendance_day_id')->nullable()->constrained('attendance_days')->nullOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->date('date')->nullable();
            $table->string('action', 10);
            $table->string('source', 20);
            $table->foreignUuid('import_batch_id')->nullable()->constrained('attendance_import_batches')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->foreignUuid('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['employee_id', 'date']);
        });

        Schema::create('attendance_day_change_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('attendance_day_change_id')->constrained('attendance_day_changes')->cascadeOnDelete();
            $table->string('field', 30);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
        });

        Schema::create('overtime_entry_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('overtime_entry_id')->nullable()->constrained('overtime_entries')->nullOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('date');
            $table->string('overtime_type', 10);
            $table->string('action', 20);
            $table->string('source', 20);
            $table->text('reason')->nullable();
            $table->foreignUuid('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['employee_id', 'date']);
        });

        Schema::create('overtime_entry_change_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('overtime_entry_change_id')->constrained('overtime_entry_changes')->cascadeOnDelete();
            $table->string('field', 30);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
        });
    }

    /** Tulis seluruh isi tabel ke CSV (baris judul = nama kolom). Tabel yang tidak ada atau kosong dilewati. */
    private function archive(string $table, string $path): void
    {
        if (! Schema::hasTable($table) || DB::table($table)->doesntExist()) {
            return;
        }

        $columns = Schema::getColumnListing($table);
        $handle = fopen('php://temp', 'w+');
        fputcsv($handle, $columns);
        DB::table($table)->orderBy('id')->lazyById(1000)->each(function (object $row) use ($handle, $columns) {
            fputcsv($handle, array_map(fn (string $column) => $row->{$column}, $columns));
        });
        rewind($handle);
        Storage::disk('local')->put($path, $handle);
        fclose($handle);
    }
};

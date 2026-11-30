<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Galat 422 Konversi Finger Print dengan KODE untuk front end:
 *
 *   { success: false, message, data: null, errors: { <field>: [pesan] }, code, file_period? }
 *
 *   file_not_recognized  file bukan laporan "Daftar Catatan" mesin (atau lebih dari 1 sheet)
 *   period_mismatch      rentang file di luar periode yang dipilih; file_period = "YYYY-MM" bulan file (null bila lintas bulan)
 *   period_locked        periode upah sudah dikunci
 *   invalid_replace      replace_conversion_id bukan draf periode + kategori yang sama dalam jangkauan admin
 */
class FingerprintConversionException extends RuntimeException
{
    public const FILE_NOT_RECOGNIZED = 'file_not_recognized';

    public const PERIOD_MISMATCH = 'period_mismatch';

    public const PERIOD_LOCKED = 'period_locked';

    public const INVALID_REPLACE = 'invalid_replace';

    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly string $field = 'file',
        public readonly ?string $filePeriod = null,
    ) {
        parent::__construct($message);
    }

    public static function fileNotRecognized(string $message = 'File bukan laporan "Daftar Catatan" dari mesin finger print. Pastikan file yang diunggah adalah ekspor laporan Daftar Catatan (1 sheet).'): self
    {
        return new self($message, self::FILE_NOT_RECOGNIZED);
    }

    public function render(): JsonResponse
    {
        $body = [
            'success' => false,
            'message' => $this->getMessage(),
            'data' => null,
            'errors' => [$this->field => [$this->getMessage()]],
            'code' => $this->errorCode,
        ];
        if ($this->errorCode === self::PERIOD_MISMATCH) {
            $body['file_period'] = $this->filePeriod;
        }

        return response()->json($body, 422);
    }
}

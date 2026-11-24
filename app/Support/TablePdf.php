<?php

namespace App\Support;

use App\Services\Payroll\PdfRenderer;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * PDF TABEL SEDERHANA (A4 mendatar) untuk ekspor daftar web, pasangan TableWorkbook: judul, perusahaan, keterangan,
 * lalu tabel No · kolom …. Angka bulat ditulis dengan pemisah ribuan.
 *
 * Dikirim sebagai FILE sementara (sama dengan TableWorkbook & ekspor PDF Daftar Upah), bukan isi string: di server
 * pengembangan `php artisan serve` respons PDF berupa string dilaporkan sampai ke klien sebagai 204 kosong (24 Nov),
 * sedangkan respons file (xlsx) normal.
 */
class TablePdf
{
    /**
     * @param  list<string>  $headers  judul kolom (tanpa "No")
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  list<array{title: string, headers: list<string>, rows: iterable<list<string|int|float|null>>}>  $sections  tabel tambahan di bawahnya
     */
    public static function download(string $fileName, string $title, ?string $note, array $headers, iterable $rows, array $sections = []): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'tabel-pdf-');
        file_put_contents($path, self::make($title, $note, $headers, $rows, $sections));

        return response()
            ->file($path, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.Str::ascii($fileName).'"; filename*=UTF-8\'\''.rawurlencode($fileName),
            ])
            ->deleteFileAfterSend();
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  list<array{title: string, headers: list<string>, rows: iterable<list<string|int|float|null>>}>  $sections
     */
    public static function make(string $title, ?string $note, array $headers, iterable $rows, array $sections = []): string
    {
        $extra = '';
        foreach ($sections as $section) {
            $extra .= '<div class="section">'.e($section['title']).'</div>'.self::table($section['headers'], $section['rows']);
        }

        $html = '<!doctype html><html><head><meta charset="utf-8"><style>'
            .'body{font-family:"'.DocumentStyle::FONT.'","DejaVu Sans",sans-serif;font-size:8pt;margin:20px 16px}'
            .'.company{font-weight:bold}.title{font-weight:bold;font-size:12pt;margin:6px 0 2px}.note{margin-bottom:8px}'
            .'table{border-collapse:collapse;width:100%}th,td{border:0.5px solid #555;padding:2px 4px;vertical-align:top}'
            .'th{background:#d9d9d9}.num{text-align:right}.section{font-weight:bold;margin:12px 0 4px}'
            .'</style></head><body>'
            .'<div class="company">'.e(DocumentStyle::COMPANY).'</div>'
            .'<div class="title">'.e($title).'</div>'
            .($note === null ? '' : '<div class="note">'.e($note).'</div>')
            .self::table($headers, $rows)
            .$extra
            .'</body></html>';

        return app(PdfRenderer::class)->render($html, 'landscape');
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<string|int|float|null>>  $rows
     */
    private static function table(array $headers, iterable $rows): string
    {
        $head = '<th>No</th>'.implode('', array_map(fn (string $header) => '<th>'.e($header).'</th>', $headers));
        $body = '';
        $number = 0;
        foreach ($rows as $values) {
            $number++;
            $cells = array_map(function ($value) {
                if (is_int($value)) {
                    return '<td class="num">'.number_format($value, 0, ',', '.').'</td>';
                }

                return '<td>'.e((string) $value).'</td>';
            }, array_values($values));
            $body .= "<tr><td class=\"num\">{$number}</td>".implode('', $cells).'</tr>';
        }

        return "<table><thead><tr>{$head}</tr></thead><tbody>{$body}</tbody></table>";
    }
}

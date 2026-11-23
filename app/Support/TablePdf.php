<?php

namespace App\Support;

use App\Services\Payroll\PdfRenderer;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * PDF TABEL SEDERHANA (A4 mendatar) untuk ekspor daftar web, pasangan TableWorkbook: judul, perusahaan, keterangan,
 * lalu tabel No · kolom …. Angka bulat ditulis dengan pemisah ribuan.
 */
class TablePdf
{
    /**
     * @param  list<string>  $headers  judul kolom (tanpa "No")
     * @param  iterable<list<string|int|float|null>>  $rows
     */
    public static function download(string $fileName, string $title, ?string $note, array $headers, iterable $rows): Response
    {
        return response(self::make($title, $note, $headers, $rows), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.Str::ascii($fileName).'"; filename*=UTF-8\'\''.rawurlencode($fileName),
        ]);
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<string|int|float|null>>  $rows
     */
    public static function make(string $title, ?string $note, array $headers, iterable $rows): string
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

        $html = '<!doctype html><html><head><meta charset="utf-8"><style>'
            .'body{font-family:"'.DocumentStyle::FONT.'","DejaVu Sans",sans-serif;font-size:8pt;margin:20px 16px}'
            .'.company{font-weight:bold}.title{font-weight:bold;font-size:12pt;margin:6px 0 2px}.note{margin-bottom:8px}'
            .'table{border-collapse:collapse;width:100%}th,td{border:0.5px solid #555;padding:2px 4px;vertical-align:top}'
            .'th{background:#d9d9d9}.num{text-align:right}'
            .'</style></head><body>'
            .'<div class="company">'.e(DocumentStyle::COMPANY).'</div>'
            .'<div class="title">'.e($title).'</div>'
            .($note === null ? '' : '<div class="note">'.e($note).'</div>')
            ."<table><thead><tr>{$head}</tr></thead><tbody>{$body}</tbody></table>"
            .'</body></html>';

        return app(PdfRenderer::class)->render($html, 'landscape');
    }
}

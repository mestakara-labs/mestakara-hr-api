<?php

namespace App\Enums;

/**
 * Status konversi finger print (fingerprint_conversions.status).
 *
 *   draft ──(Terapkan)──> applied ──(konversi lain periode+kategori+sub unit sama diterapkan)──> superseded
 *     ^                      │
 *     └──(Batalkan Penerapan)┘   (konversi yang tadinya digantikan kembali applied)
 */
enum FingerprintConversionStatus: string
{
    use HasValues;

    case Draft = 'draft';
    case Applied = 'applied';
    case Superseded = 'superseded';
}

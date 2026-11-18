<?php

namespace App\Enums;

/** Status curhat: Baru, Dibaca, Perlu Tindak Lanjut (batas 2 hari kerja, oleh Admin SDM), Selesai. */
enum WellbeingNoteStatus: string
{
    use HasValues;

    case New = 'new';
    case Read = 'read';
    case NeedsFollowUp = 'needs_follow_up';
    case Done = 'done';
}

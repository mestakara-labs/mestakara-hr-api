<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Log akses curhat: opened | status_changed | note_changed. Hanya ditambah. */
#[Fillable(['wellbeing_note_id', 'user_id', 'user_name', 'action', 'detail'])]
class WellbeingNoteAccessLog extends Model
{
    use AppendOnly, HasUuids;

    public const UPDATED_AT = null;

    public const OPENED = 'opened';

    public const STATUS_CHANGED = 'status_changed';

    public const NOTE_CHANGED = 'note_changed';

    public function note(): BelongsTo
    {
        return $this->belongsTo(WellbeingNote::class, 'wellbeing_note_id');
    }
}

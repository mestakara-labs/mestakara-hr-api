<?php

namespace App\Enums;

/** Cara pasangan ID mesin -> karyawan disimpan admin (machine_id_mappings.match_method). */
enum MachineIdMatchMethod: string
{
    use HasValues;

    /** Admin memilih karyawan untuk ID yang tidak dikenal. */
    case ManualPicked = 'manual_picked';
    /** Admin mengonfirmasi karyawan yang No. Registrasinya cocok tetapi namanya berbeda. */
    case ManualNameConfirmed = 'manual_name_confirmed';
    /** ID mesin diabaikan (bukan karyawan, mis. akun uji mesin). employee_id NULL. */
    case Ignored = 'ignored';
}

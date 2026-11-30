<?php

namespace App\Enums;

/** Kejadian di riwayat pasangan ID mesin (machine_id_mapping_histories.action). */
enum MachineIdMappingAction: string
{
    use HasValues;

    case Created = 'created';
    case Changed = 'changed';
    case Ignored = 'ignored';
    /** Pasangan dilepas: ID kembali ke pencocokan otomatis lewat No. Registrasi. */
    case Released = 'released';
}

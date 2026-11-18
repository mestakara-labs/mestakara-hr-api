<?php

namespace App\Enums;

/** Mood saat absen (PRD MOOD-01), sama dengan mobile/lib/features/wellbeing. */
enum Mood: string
{
    use HasValues;

    case Happy = 'senang';
    case Excited = 'semangat';
    case Neutral = 'biasa';
    case Tired = 'lelah';
    case Stressed = 'stres';
}

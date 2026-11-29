<?php

namespace App\Enums;

/**
 * A letter the collectors give one copy of a card against their other copies of it,
 * so everyone can see which copies are worth sending off for grading.
 */
enum CopyGrade: string
{
    case A = 'A';
    case B = 'B';
    case C = 'C';
    case D = 'D';
    case F = 'F';
}

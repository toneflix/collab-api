<?php

namespace App\Enums;

/**
 * The part a person played in making a track, as stores list it in credits.
 */
enum ContributorRole: string
{
    case COMPOSER = 'composer';
    case LYRICIST = 'lyricist';
    case PRODUCER = 'producer';
    case ARRANGER = 'arranger';
    case PERFORMER = 'performer';
    case MIXING_ENGINEER = 'mixing_engineer';
    case MASTERING_ENGINEER = 'mastering_engineer';
    case RECORDING_ENGINEER = 'recording_engineer';

    public function title(): string
    {
        return match ($this) {
            self::COMPOSER => 'Composer',
            self::LYRICIST => 'Lyricist',
            self::PRODUCER => 'Producer',
            self::ARRANGER => 'Arranger',
            self::PERFORMER => 'Performer',
            self::MIXING_ENGINEER => 'Mixing engineer',
            self::MASTERING_ENGINEER => 'Mastering engineer',
            self::RECORDING_ENGINEER => 'Recording engineer',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

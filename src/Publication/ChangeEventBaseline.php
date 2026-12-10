<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication;

use DateTimeImmutable;
use DateTimeInterface;

final class ChangeEventBaseline
{
    public static function date(Publication $publication): DateTimeInterface
    {
        $date = $publication->metadataByKey('changeEventsSince');

        return $date ? new DateTimeImmutable($date) : $publication->build()->dateCreated();
    }
}
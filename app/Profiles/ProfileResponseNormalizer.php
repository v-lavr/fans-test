<?php

namespace App\Profiles;

use UnexpectedValueException;

final class ProfileResponseNormalizer
{
    /** @return array{likes: int, revision: ?int} */
    public function normalize(object $data): array
    {
        $revision = $data->revision ?? null;
        if (isset($data->error) || (property_exists($data, 'revision') && (! is_int($revision) || $revision < 0))) {
            throw new UnexpectedValueException('Invalid profile');
        }

        $likes = match (true) {
            property_exists($data, 'reactedCount') => $data->reactedCount,
            property_exists($data, 'likes') => $data->likes,
            default => $data->profile->likes ?? null,
        };

        if (! is_int($likes) || $likes < 0) {
            throw new UnexpectedValueException('Invalid likes');
        }

        return ['likes' => $likes, 'revision' => $revision];
    }
}

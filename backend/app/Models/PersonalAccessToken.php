<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Sanctum login tokens, with one speed-up: Sanctum saves "last used at" on EVERY
 * request, which is an extra trip to the database each click. Here it is saved
 * at most once every 5 minutes, which is plenty to see when a token was used.
 */
class PersonalAccessToken extends SanctumToken
{
    public const LAST_USED_EVERY_SECONDS = 300;

    protected $table = 'personal_access_tokens';

    public function save(array $options = []): bool
    {
        $dirty = array_keys($this->getDirty());
        $previous = $this->getOriginal('last_used_at');

        if ($this->exists && $dirty === ['last_used_at'] && $previous !== null
            && $this->asDateTime($previous)->diffInSeconds(now(), true) < self::LAST_USED_EVERY_SECONDS) {
            $this->syncOriginalAttribute('last_used_at'); // skip the write

            return true;
        }

        return parent::save($options);
    }
}
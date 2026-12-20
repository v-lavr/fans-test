<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laravel\Scout\Searchable;

#[Fillable(['scope', 'username'])]
class Profile extends Model
{
    use Searchable;

    protected function casts(): array
    {
        return [
            'retry_at' => 'immutable_datetime',
            'queued_at' => 'immutable_datetime',
            'last_attempt_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
            'next_due_at' => 'immutable_datetime',
            'raw_payload' => 'object',
            'likes' => 'integer',
            'revision' => 'integer',
            'external_id' => 'integer',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public static function activeScope(): string
    {
        $name = config('profiles.provider');

        return config('profiles.sources')[$name]['scope'] ?? throw new \InvalidArgumentException('Unknown profile provider.');
    }

    public function scopeDue(Builder $query): void
    {
        $query->where('scope', self::activeScope())->where(function (Builder $q) {
            $q->whereNull('next_due_at')->orWhere('next_due_at', '<=', now());
        });
    }

    public function isDue(): bool
    {
        return ! $this->next_due_at || $this->next_due_at->lte(now());
    }

    public static function intervalHours(int $likes): int
    {
        return $likes > 100000 ? 24 : 72;
    }

    public function toSearchableArray(): array
    {
        return $this->only('username', 'display_name');
    }
}

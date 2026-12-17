<?php

declare(strict_types=1);

namespace Igniter\Socialite\Models;

use Igniter\Flame\Database\Model;
use Illuminate\Database\Eloquent\Attributes\Fillable;

/**
 * Provider Model
 *
 * @property int $id
 * @property int|null $user_id
 * @property string|null $provider
 * @property string|null $provider_id
 * @property string|null $token
 * @property string|null $user_type
 * @mixin Model
 */
#[Fillable(['user_type', 'user_id', 'provider', 'provider_id', 'token'])]
class Provider extends Model
{
    /**
     * @var string The database table used by the model.
     */
    public $table = 'igniter_socialite_providers';

    /**
     * @var array Relations
     */
    public $relation = [
        'morphTo' => [
            'user' => [],
        ],
    ];

    public function applyUser($user): static
    {
        $this->user_id = $user->getKey();
        $this->user_type = $user->getMorphClass();

        return $this;
    }

    public function scopeWhereUser($query, $user): void
    {
        $query->where('user_id', $user->getKey());
        $query->where('user_type', $user->getMorphClass());
    }
}

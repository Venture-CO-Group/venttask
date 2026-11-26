<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;

/**
 * The signed-in account: a ventSSO `sub` plus personal settings. ventSSO owns identity and
 * credentials, so there is no password and no remember token here.
 *
 * @property string $sub
 * @property string|null $name
 * @property string|null $email
 * @property string $locale
 * @property string $timezone
 * @property int|null $week_start null = the language default
 * @property string|null $last_workspace_id
 */
class UserProfile extends Model implements AuthenticatableContract
{
    use Authenticatable;

    protected $table = 'user_profiles';

    protected $primaryKey = 'sub';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['sub', 'name', 'email', 'locale', 'timezone'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['ui_prefs' => 'array', 'week_start' => 'integer'];
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    /** No "remember me" column: ventSSO keeps the long-lived session. */
    public function getRememberTokenName(): string
    {
        return '';
    }
}

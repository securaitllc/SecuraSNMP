<?php

namespace App\Models;

use App\Support\Roles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'is_active',
        'avatar',
        'mfa_required',
        'can_check_email',
        'can_use_next_ui',
        'must_change_password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_last_ts',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'mfa_required' => 'boolean',
            'can_check_email' => 'boolean',
            'can_use_next_ui' => 'boolean',
            'must_change_password' => 'boolean',
            // Secret + recovery codes are encrypted at rest.
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            // When credentials were last actually typed — the clock for the
            // absolute session limit. See EnforceMaxSessionAge.
            'last_login_at' => 'datetime',
            'session_epoch' => 'integer',
        ];
    }

    /** Admin or above — on the rank ladder, so super_admin is never denied what admin gets. */
    public function isAdmin(): bool
    {
        return Roles::rank($this->role) >= Roles::rank('admin');
    }

    /**
     * End every session and remember-me cookie this account holds, on any session
     * driver: the new remember token voids the cookies, and the bumped epoch voids
     * each session on its next request (EnforceMaxSessionAge compares them).
     */
    public function pushSubscriptions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function revokeSessions(): void
    {
        $this->forceFill([
            'remember_token' => Str::random(60),
            'session_epoch' => (int) $this->session_epoch + 1,
        ])->saveQuietly();

        // Phones that opted into alarm push are sessions too: a lost or reassigned
        // device must stop receiving the network's state.
        $this->pushSubscriptions()->delete();
    }

    /** Top tier — gates the super-admin-only OSINT tool. Existing admins are NOT super-admins. */
    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /** Two-factor is only "on" once the user has proven a code (confirmed). */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /** May use the email check: the per-user switch, or the tier that has all of OSINT. */
    public function canCheckEmail(): bool
    {
        return (bool) $this->can_check_email || $this->role === 'super_admin';
    }

    /** May use the next interface: the per-user switch, super admins, or everyone once it is the default. */
    public function canUseNextUi(): bool
    {
        return (bool) $this->can_use_next_ui || $this->role === 'super_admin' || config('app.ui_default') === 'next';
    }

    /** May run ping, traceroute and the SNMP test, and write notes: Help Desk and above. */
    public function canTroubleshoot(): bool
    {
        return Roles::rank($this->role) >= Roles::rank('helpdesk');
    }

    /** Whether this account must use two-factor: per-user opt-in, or the global master. */
    public function mustUseTwoFactor(): bool
    {
        // Wall-display kiosk accounts never do MFA — they log in once on a TV and
        // stay authenticated via remember-me; a TOTP prompt would defeat that.
        if ($this->role === 'display') {
            return false;
        }

        return (bool) $this->mfa_required || (bool) config('mfa.enforced');
    }
}

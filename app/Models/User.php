<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Payment\PaymentProof;
use App\Support\Locales;
use App\Support\ReferenceCode;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use SensitiveParameter;
use Spatie\LaravelPasskeys\Models\Concerns\HasPasskeys;
use Spatie\LaravelPasskeys\Models\Concerns\InteractsWithPasskeys;

class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasLocalePreference, HasName, HasPasskeys
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, InteractsWithPasskeys, Notifiable;

    /**
     * Members and admins share the panel; per-resource gating handles the rest. Disabled
     * members are refused, which also ends a session that was open when they were disabled.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return ! $this->isDisabled();
    }

    /** The nickname when set, otherwise the full name. */
    protected function displayName(): Attribute
    {
        return Attribute::get(fn (): string => $this->nickname ?? $this->name);
    }

    public function getFilamentName(): string
    {
        return $this->display_name;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'nickname',
        'email',
        'password',
        'is_admin',
        'is_super_admin',
        'is_treasurer',
        'member_category_id',
        'custom_fee',
        'birthday',
        'birthday_email_sent_at',
        'activated_at',
    ];

    /**
     * Language for notifications and email. Laravel renders each notification in
     * the recipient's preference; disabled or unset falls back to English.
     */
    public function preferredLocale(): string
    {
        // Not config('app.locale'): App::setLocale() rewrites it, so it is the sender's language.
        return Locales::isEnabled($this->locale) ? $this->locale : 'en';
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'app_authentication_secret',
        'app_authentication_recovery_codes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_super_admin' => 'boolean',
            'is_treasurer' => 'boolean',
            'custom_fee' => 'decimal:2',
            'birthday' => 'date',
            'birthday_email_sent_at' => 'datetime',
            'activated_at' => 'datetime',
            'invited_at' => 'datetime',
            'disabled_at' => 'datetime',
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
            'passkey_prompt_dismissed_at' => 'datetime',
        ];
    }

    /**
     * Return an empty string rather than null when no password has been set.
     * This prevents password_verify() from receiving null (a deprecation in
     * PHP 8.2+ and a TypeError in PHP 9), ensuring unclaimed users are cleanly
     * rejected by Auth::attempt without any warning.
     */
    public function getAuthPassword(): string
    {
        return $this->password ?? '';
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        $this->forceFill(['app_authentication_secret' => $secret])->save();
    }

    /** The account name shown in the member's authenticator app. */
    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    /** @return ?array<string> Hashed by Filament before they get here. */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->app_authentication_recovery_codes;
    }

    /** @param  ?array<string>  $codes */
    public function saveAppAuthenticationRecoveryCodes(#[SensitiveParameter] ?array $codes): void
    {
        $this->forceFill(['app_authentication_recovery_codes' => $codes])->save();
    }

    /**
     * Admins must have an authenticator app from config('auth.admin_mfa_enforced_from') on;
     * members may turn one on but never have to.
     */
    public function mustSetUpMultiFactorAuthentication(): bool
    {
        if (! $this->is_admin || filled($this->getAppAuthenticationSecret())) {
            return false;
        }

        $enforcedFrom = self::adminMultiFactorAuthenticationEnforcedFrom();

        return $enforcedFrom === null || ! $enforcedFrom->isFuture();
    }

    /** An admin still inside the grace period without an authenticator app: they get the MFA banner. */
    public function shouldBeRemindedAboutMultiFactorAuthentication(): bool
    {
        $enforcedFrom = self::adminMultiFactorAuthenticationEnforcedFrom();

        return $this->is_admin && $enforcedFrom?->isFuture() && blank($this->getAppAuthenticationSecret());
    }

    /**
     * The "add a passkey" banner: anyone without one who hasn't dismissed it. The MFA banner
     * outranks it, so an admin who has to act on MFA sees only that.
     */
    public function shouldBeOfferedAPasskey(): bool
    {
        return $this->passkey_prompt_dismissed_at === null
            && ! $this->shouldBeRemindedAboutMultiFactorAuthentication()
            && ! $this->passkeys()->exists();
    }

    /** The cutoff for admins, or null when unset (enforced already). */
    public static function adminMultiFactorAuthenticationEnforcedFrom(): ?Carbon
    {
        $date = config('auth.admin_mfa_enforced_from');

        return filled($date) ? Carbon::parse($date)->startOfDay() : null;
    }

    public function isSuperAdmin(): bool
    {
        return $this->is_admin && $this->is_super_admin;
    }

    /** Finance summary access: an admin who is a treasurer or super-admin. */
    public function canManageFinance(): bool
    {
        return $this->is_admin && ($this->is_treasurer || $this->is_super_admin);
    }

    /** Bank statement import: the club treasurer only (a super-admin is not enough). */
    public function canImportBankStatements(): bool
    {
        return $this->is_admin && $this->is_treasurer;
    }

    /** What the member puts in the bank transfer reference so the statement can be matched. */
    protected function paymentReference(): Attribute
    {
        return Attribute::get(fn (): string => ReferenceCode::for($this->id));
    }

    public function isActivated(): bool
    {
        return $this->activated_at !== null;
    }

    /** How long an invitation stays open before the unclaimed account is disabled. */
    public const INVITATION_VALID_DAYS = 30;

    public function invitationExpiresAt(): ?Carbon
    {
        return $this->invited_at?->copy()->addDays(self::INVITATION_VALID_DAYS);
    }

    /**
     * A disabled member can't sign in or claim, isn't billed and gets no notifications.
     * Two ways to get here: an admin disabled them (disabled_at, e.g. they resigned), or
     * they were invited and never claimed within the window.
     */
    public function isDisabled(): bool
    {
        return $this->isManuallyDisabled() || $this->invitationExpired();
    }

    public function isManuallyDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * Invited, never claimed, and the invitation has run out. Derived rather than stored, so
     * no job has to flip it, and resending the invitation (a fresh invited_at) re-enables
     * the account. Members who were never invited never expire.
     */
    public function invitationExpired(): bool
    {
        return $this->activated_at === null
            && $this->invited_at !== null
            && $this->invitationExpiresAt()->isPast();
    }

    /** Same rule as isDisabled(), as a query. */
    public function scopeDisabled(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNotNull('disabled_at')
            ->orWhere(fn (Builder $q) => $q->whereNull('activated_at')
                ->where('invited_at', '<=', now()->subDays(self::INVITATION_VALID_DAYS))));
    }

    /** Everyone isDisabled() is false for: who gets bills, notifications and appears in pickers. */
    public function scopeEnabled(Builder $query): void
    {
        $query->whereNull('disabled_at')
            ->where(fn (Builder $q) => $q->whereNotNull('activated_at')
                ->orWhereNull('invited_at')
                ->orWhere('invited_at', '>', now()->subDays(self::INVITATION_VALID_DAYS)));
    }

    public function memberCategory()
    {
        return $this->belongsTo(MemberCategory::class);
    }

    public function paymentProofs(): HasMany
    {
        return $this->hasMany(PaymentProof::class);
    }

    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    /**
     * iPhone (APNs) device tokens this member has registered (used by the apn notification channel):
     * every token that is not Android. Before Android push every row went to APNs and the API took
     * any platform string, so an old row spelled "iOS" or "iphone" must keep getting its push.
     * `platform` is NOT NULL (default 'ios'), so `!=` misses no row.
     */
    public function routeNotificationForApn(): array
    {
        return $this->deviceTokens()->where('platform', '!=', 'android')->pluck('token')->all();
    }

    /** Android (FCM) device tokens this member has registered, stale ones included. */
    public function routeNotificationForFcm(): array
    {
        return $this->deviceTokens()->where('platform', 'android')->pluck('token')->all();
    }

    /** Whether an Android device confirmed its token recently enough to count as reachable. */
    public function hasFreshAndroidPush(): bool
    {
        return $this->deviceTokens()
            ->where('platform', 'android')
            ->where('confirmed_at', '>=', now()->subDays(config('push.android_fresh_days')))
            ->exists();
    }

    /**
     * The member's available credit: the sum of every verified payment proof's
     * unallocated remainder (amount_verified minus what it has paid towards bills).
     */
    public function getCreditAttribute(): float
    {
        $credit = $this->paymentProofs()
            ->where('status', 'verified')
            ->withSum('allocations', 'amount_allocated')
            ->get()
            ->sum(fn (PaymentProof $proof) => (float) $proof->amount_verified
                - (float) $proof->allocations_sum_amount_allocated);

        return round($credit, 2);
    }

    /**
     * Priority Logic:
     * 1. Individual custom_fee override.
     * 2. Category default_fee.
     * 3. Default to 0.
     */
    public function getActiveFeeAttribute(): float
    {
        if ($this->custom_fee !== null) {
            return (float) $this->custom_fee;
        }

        return (float) ($this->memberCategory?->default_fee ?? 0);
    }
}

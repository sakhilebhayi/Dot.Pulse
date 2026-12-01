<?php

namespace App\Sso;

use App\Actions\Ecosystem\ApplyEntitlementAtSignIn;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use App\Services\Pulse\Entities\VerificationService;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Pulse' users table. Matching rules and the claim flow live in the
 * package; this class only reads and writes users. It never touches a password, two-factor settings or tokens. After a
 * sign-in it syncs the email address from InfoDot (S-01) and applies the company entitlement decision (S-02).
 */
class PulseProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        if (! $user instanceof User) {
            return;
        }

        // Same as the /auth/ecosystem receiver: every sign-in makes sure the PulseProfile exists (an existing row, and its
        // moderator/admin role, is never rewritten) and lets a page linked to an InfoDot company re-read what InfoDot says.
        // Platform roles are never read from the token. Never blocks sign-in.
        app(ProvisionUserFromInfoDot::class)->ensureProfile($user);

        // S-01: InfoDot owns the email address; the verified one in the token replaces whatever is stored here.
        try {
            app(ProvisionUserFromInfoDot::class)->syncEmail($user, (string) ($claims['email'] ?? ''));
        } catch (\Throwable $e) {
            report($e);
        }

        // S-02: the same R-50 entitlement decision the legacy receiver makes (fails closed for the personal workspace).
        try {
            app(ApplyEntitlementAtSignIn::class)($user);
        } catch (\Throwable $e) {
            report($e);

            if (request()->hasSession()) {
                request()->session()->put(EnsureCompanyEntitled::PERSONAL, false);
            }
        }

        try {
            app(VerificationService::class)->refreshForUser($user);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
    }
}

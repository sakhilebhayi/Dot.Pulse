<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\DisplayName;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

/**
 * The account form on /user/profile. InfoDot owns the email address (S-01): it is never changed here, whatever the
 * request carries, and it is synced from InfoDot at each sign-in instead (see App\Sso\PulseProvisioner). Page
 * invitations and the sign-in match on that address, so a locally typed one would let a person pose as someone else.
 * The display name stays editable and goes through the content rules first (U-01).
 */
class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'photo' => ['nullable', 'mimes:jpg,jpeg,png', 'max:1024'],
        ])->validateWithBag('updateProfileInformation');

        $name = app(DisplayName::class)->check($user, (string) $input['name'], 'updateProfileInformation');

        if (isset($input['photo'])) {
            $user->updateProfilePhoto($input['photo']);
        }

        $user->forceFill(['name' => $name])->save();
    }
}

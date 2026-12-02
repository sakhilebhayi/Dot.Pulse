<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use App\Models\User;
use App\Services\Pulse\Lines\AuditLog;
use App\Services\Pulse\Lines\PrivacyEraser;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

class DeleteUser implements DeletesUsers
{
    /**
     * Create a new action instance.
     */
    public function __construct(protected DeletesTeams $deletesTeams) {}

    /**
     * Delete the given user.
     */
    public function delete(User $user): void
    {
        // EA-2 (D-01): a page only this person owns would be left with nobody (and used to be deleted with them, with the other
        // people's records on it). They hand it over first.
        $stuck = PrivacyEraser::pagesNeedingAnOwner($user);

        if ($stuck !== []) {
            throw ValidationException::withMessages([
                'password' => 'You are the only owner of '.implode(', ', $stuck).'. Give another person ownership of '.(count($stuck) === 1 ? 'it' : 'each').' (or remove the page) before you delete your account.',
            ])->errorBag('deleteUser');
        }

        DB::transaction(function () use ($user) {
            // The same eraser as "Erase my data": words in other people's threads, reviews, notifications and uploaded files go first, and
            // what other people keep (their half of a conversation, a review of a page) stays, no longer linked to this account.
            PrivacyEraser::erase($user);

            // Every notification held for this account, whatever sent it.
            DB::table('notifications')->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)->delete();

            $this->deleteTeams($user);
            $user->deleteProfilePhoto();
            $user->tokens->each->delete();
            $user->delete();

            AuditLog::record(null, 'account.delete', null);
        });
    }

    /**
     * Delete the teams and team associations attached to the user.
     */
    protected function deleteTeams(User $user): void
    {
        $user->teams()->detach();

        $user->ownedTeams->each(function (Team $team) {
            $this->deletesTeams->delete($team);
        });
    }
}

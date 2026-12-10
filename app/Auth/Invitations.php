<?php

namespace App\Auth;

use Illuminate\Support\Facades\Mail;

/**
 * Makes the link with which a user sets their own password, and sends it to
 * their email when they have one. Nobody ever sets another user's password.
 * The database decides who may make a link for whom (part 24).
 */
class Invitations
{
    public function __construct(private UserTokens $tokens) {}

    /**
     * @param  object  $user  a row of users
     * @return array{link: string, emailed: bool, life: string}
     */
    public function send(object $user): array
    {
        // never signed in: an invitation (a week); otherwise a reset link (an hour)
        $purpose = $user->password_hash === null ? 'invite' : 'password_reset';
        $link = route('password.set', ['token' => $this->tokens->issue($user->id, $purpose)]);
        $life = $purpose === 'invite' ? 'for 7 days' : 'for one hour';
        $emailed = false;

        if ($user->email) {
            try {
                Mail::raw(
                    "Hello {$user->full_name},\n\nYou have a login for ".config('app.name').". Your username is {$user->username}.\n\n".
                    "Use this link to set your own password. It works once, {$life}:\n\n{$link}\n",
                    fn ($mail) => $mail->to($user->email)->subject(config('app.name').': set your password')
                );
                $emailed = true;
            } catch (\Throwable $e) {
                report($e);     // the link is still shown on the screen
            }
        }

        return ['link' => $link, 'emailed' => $emailed, 'life' => $life];
    }
}

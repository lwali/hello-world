<?php

namespace App\Livewire\Member;

use App\Member\MemberSession;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A login that is a member of several churches chooses which one to look at.
 * With no church yet (a sign-up the office still has to look at) the same
 * screen tells them to wait.
 */
#[Layout('layouts.member-guest')]
#[Title('Choose a church')]
class ChooseChurch extends Component
{
    public function choose(string $churchId, MemberSession $member)
    {
        // Only a church the database lists for this login can be entered.
        abort_unless(in_array($churchId, array_column($member->churches(), 'church_id'), true), 403);

        session()->put(MemberSession::CHURCH, $churchId);

        return redirect()->route('member.home');
    }

    public function render(MemberSession $member)
    {
        return view('livewire.member.choose-church', [
            'churches' => $member->churches(),
            'current' => session(MemberSession::CHURCH),
        ]);
    }
}

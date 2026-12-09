<?php

namespace App\Livewire\Auth;

use App\Tenancy\ChurchContext;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.guest')]
#[Title('Choose a church')]
class ChooseChurch extends Component
{
    public function choose(string $churchId, ChurchContext $context)
    {
        // Only a church the database lists for this user can be entered.
        if (! array_key_exists($churchId, $context->churchesFor(Auth::id()))) {
            abort(403);
        }

        session()->put('church_id', $churchId);

        return redirect()->route('home');
    }

    public function render(ChurchContext $context)
    {
        return view('livewire.auth.choose-church', [
            'churches' => $context->churchesFor(Auth::id()),
            'current' => session('church_id'),
        ]);
    }
}

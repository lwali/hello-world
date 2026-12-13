<?php

namespace App\Livewire;

use App\Conference\Conferences;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Home')]
class Home extends Component
{
    public function render(Conferences $conferences)
    {
        $churchId = session('church_id');

        return view('livewire.home', [
            'roles' => $churchId === null ? [] : DB::connection('staff')->table('church_user_roles as cur')
                ->join('roles as r', fn ($join) => $join->on('r.church_id', '=', 'cur.church_id')->on('r.id', '=', 'cur.role_id'))
                ->where('cur.user_id', Auth::id())
                ->orderBy('r.name')
                ->pluck('r.name')
                ->all(),
            'hasChurch' => $churchId !== null,
            'conferences' => array_map(fn ($o) => $o->name, array_values($conferences->mine())),
        ]);
    }
}

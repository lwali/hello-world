<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\StaffScreen;
use App\Support\ServerCheck;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Platform admin: is this server ready for live churches? HTTPS, the upload
 * limit, the scheduler, the message sender, backups and the rest of
 * docs/go-live.md, checked as the web site itself sees them.
 */
#[Layout('layouts.app')]
#[Title('Server check')]
class Server extends Component
{
    use StaffScreen;

    public const PLATFORM = true;

    public function render()
    {
        return view('livewire.platform.server', ['checks' => ServerCheck::run(request()->isSecure())]);
    }
}

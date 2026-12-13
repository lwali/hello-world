<?php

namespace App\View;

use App\Support\Menu;
use App\Tenancy\ChurchStatus;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** Gives the staff frame its church name, menu and banners. */
class FrameComposer
{
    public function __construct(private Menu $menu, private ChurchStatus $status) {}

    public function compose(View $view): void
    {
        $user = Auth::user();
        $churchId = session('church_id');

        $view->with([
            'frameUser' => $user,
            'churchName' => $churchId ? $this->status->churchName($churchId) : null,
            'menu' => $this->menu->for($user, $churchId !== null),
            'access' => $churchId ? $this->status->access() : 'full',
            'smsCredit' => $churchId ? $this->status->smsCredit() : null,
            'whatsappCredit' => $churchId ? $this->status->whatsappCredit() : null,
            'transfersWaiting' => $churchId ? $this->status->transfersWaiting() : 0,
            'billing' => $churchId ? $this->status->billing() : null,
        ]);
    }
}

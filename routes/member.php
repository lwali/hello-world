<?php

use App\Http\Middleware\EnsureMemberAccess;
use App\Livewire\Member;
use App\Member\ChatFiles;
use App\Member\MemberSession;
use App\Reports\Download;
use App\Reports\MemberStatement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
| The member app: everything a church member does for themself, under /m.
|
| It is a PWA: these pages, a manifest and a service worker (scope /m/), so a
| member can put it on the phone's home screen. It is kept apart from the staff
| screens (own routes, own layouts, the database's member connection) so that an
| installed app can later wrap or replace these pages; docs/member-app.md says how.
|
| Every signed-in page reads and writes through the "member" connection: the
| database role that sees only the member's own records.
*/

// ---- what makes it installable ---------------------------------------------
Route::get('/m/manifest.webmanifest', function () {
    return response()->json([
        'id' => '/m',
        'name' => config('app.name'),
        'short_name' => config('app.name'),
        'description' => __('Your giving at your church'),
        'lang' => app()->getLocale(),
        'start_url' => '/m/home',
        'scope' => '/m/',
        'display' => 'standalone',
        'orientation' => 'portrait',
        'background_color' => '#f1f5f9',
        'theme_color' => '#115e59',
        'icons' => [
            ['src' => asset('member/icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => asset('member/icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => asset('member/icon-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ],
        'shortcuts' => [
            ['name' => __('Give'), 'url' => '/m/give'],
            ['name' => __('Chat'), 'url' => '/m/chat'],
        ],
    ], 200, ['Content-Type' => 'application/manifest+json']);
})->name('member.manifest');

// The service worker is served from /m/ so that its scope is the member app only.
Route::get('/m/sw.js', function () {
    return response()->view('member.sw', ['version' => substr(md5((string) @filemtime(public_path('build/manifest.json'))), 0, 8)])
        ->header('Content-Type', 'application/javascript')
        ->header('Cache-Control', 'no-cache');
})->name('member.sw');

Route::view('/m/offline', 'member.offline')->name('member.offline');

// ---- before sign-in ---------------------------------------------------------
Route::middleware('guest')->group(function () {
    Route::get('/m/login', Member\Login::class)->name('member.login');
    Route::get('/m/join/{church?}', Member\Join::class)->name('member.join');
    Route::get('/m/forgot', Member\Forgot::class)->name('member.forgot');
});

// ---- signed in ----------------------------------------------------------------
Route::middleware('auth')->group(function () {
    Route::post('/m/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('member.login');
    })->name('member.logout');

    // several churches: choose one. None yet: wait for the office.
    Route::get('/m/church', Member\ChooseChurch::class)->name('member.church');
    Route::get('/m/waiting', Member\ChooseChurch::class)->name('member.waiting');

    Route::middleware(EnsureMemberAccess::class)->group(function () {
        // the service worker's scope is /m/, so the first screen lives inside it
        Route::redirect('/m', '/m/home');
        Route::get('/m/home', Member\Home::class)->name('member.home');
        Route::get('/m/give', Member\Give::class)->name('member.give');
        Route::get('/m/giving', Member\Giving::class)->name('member.giving');
        Route::get('/m/pledges', Member\Pledges::class)->name('member.pledges');
        Route::get('/m/chat', Member\Chat::class)->name('member.chat');
        Route::get('/m/me', Member\Me::class)->name('member.me');

        // The member's own statement as a PDF: my_statement (part 13), laid out
        // exactly as the office's copy, in the member's language.
        Route::get('/m/giving/statement.pdf', function (Request $request, MemberSession $member) {
            $asked = $request->validate([
                'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from', 'basis' => 'nullable|in:sabbath,actual',
            ]);
            $frame = $member->open();
            app()->setLocale($frame->language);
            $data = json_decode((string) DB::connection('member')->scalar(
                'select my_statement(?, ?, ?)', [$asked['from'], $asked['to'], ($asked['basis'] ?? 'actual') === 'actual']
            ), true);

            return Download::respond(MemberStatement::document($data), 'pdf', 'statement-'.$asked['from'].'-to-'.$asked['to'], $frame->timezone);
        })->name('member.statement.download');

        // A photo or PDF of the member's own conversation; the database's view decides.
        Route::get('/m/chat/file/{attachment}', function (string $attachment) {
            abort_unless(Str::isUuid($attachment), 404);
            $file = DB::connection('member')->selectOne(
                "select a ->> 'storage_key' as storage_key, a ->> 'file_name' as file_name, a ->> 'content_type' as content_type
                   from v_my_messages m, jsonb_array_elements(m.attachments) a
                  where a ->> 'attachment_id' = ?", [$attachment]
            );
            abort_if($file === null, 404);

            return ChatFiles::respond($file->storage_key, $file->file_name, $file->content_type);
        })->name('member.chat.file');
    });
});

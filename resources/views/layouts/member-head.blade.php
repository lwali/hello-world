{{--
    What makes the member app a PWA: the manifest, the icons, the colour of the
    phone's bars, and the service worker (public route /m/sw.js, scope /m/).
    A later installed app can wrap the same pages; see docs/member-app.md.
--}}
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#115e59">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="{{ config('app.name') }}">
<link rel="manifest" href="{{ route('member.manifest') }}">
<link rel="icon" type="image/png" sizes="192x192" href="{{ asset('member/icon-192.png') }}">
<link rel="apple-touch-icon" href="{{ asset('member/icon-180.png') }}">
<title>{{ __($title ?? '') }} · {{ config('app.name') }}</title>
@vite(['resources/css/app.css', 'resources/js/app.js'])
<script>
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => navigator.serviceWorker.register('{{ route('member.sw') }}', { scope: '{{ url('/m') }}/' }).catch(() => {}));
    }
    // the browser offers "install" once; the More screen shows a button for it
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        window.ghalaInstall = event;
        window.dispatchEvent(new CustomEvent('ghala-can-install'));
    });
</script>

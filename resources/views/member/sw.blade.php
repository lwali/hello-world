// The member app's service worker (scope /m/).
//
// It keeps the app's own files (styles, script, icons) and one "no connection"
// page on the phone. A member's giving is personal, so no page with their
// records is ever kept on the phone: every page comes from the server, and
// without a connection the member sees the "no connection" page instead.
const VERSION = 'ghala-member-{{ $version }}';
const OFFLINE = '{{ route('member.offline') }}';
const SHELL = [OFFLINE, '{{ asset('member/icon-192.png') }}'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(VERSION).then((cache) => cache.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((names) => Promise.all(names.filter((name) => name.startsWith('ghala-member-') && name !== VERSION).map((name) => caches.delete(name))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    if (request.method !== 'GET') {
        return;
    }

    // a page: always from the server; the "no connection" page when there is none
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE)));

        return;
    }

    // the app's own files, which change their name when they change: phone first
    const url = new URL(request.url);
    if (url.origin === self.location.origin && (url.pathname.startsWith('/build/') || url.pathname.startsWith('/member/'))) {
        event.respondWith(
            caches.match(request).then((kept) => kept || fetch(request).then((response) => {
                if (response.ok) {
                    const copy = response.clone();
                    caches.open(VERSION).then((cache) => cache.put(request, copy));
                }

                return response;
            }))
        );
    }
});

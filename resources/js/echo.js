import Echo from 'laravel-echo';

import Pusher from 'pusher-js';
window.Pusher = Pusher;

const reverbAppKey = String(import.meta.env.VITE_REVERB_APP_KEY ?? '').trim();

if (!reverbAppKey) {
    throw new Error('Realtime client configuration is missing.');
}

const configuredHost = import.meta.env.VITE_REVERB_HOST;
const configuredPort = Number(import.meta.env.VITE_REVERB_PORT || 0);
const loopbackHosts = new Set(['localhost', '127.0.0.1', '::1']);
const pageHost = window.location.hostname;
const pageIsRemote = !loopbackHosts.has(pageHost);
const usePageOrigin = pageIsRemote && (!configuredHost || loopbackHosts.has(configuredHost));
const forceTLS = window.location.protocol === 'https:'
    || (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https';
const defaultPort = forceTLS ? 443 : 80;

window.Echo = new Echo({
    broadcaster: 'reverb',
    key: reverbAppKey,
    wsHost: usePageOrigin ? pageHost : configuredHost,
    wsPort: usePageOrigin ? defaultPort : (configuredPort || 80),
    wssPort: usePageOrigin ? defaultPort : (configuredPort || 443),
    forceTLS,
    enabledTransports: ['ws', 'wss'],
});

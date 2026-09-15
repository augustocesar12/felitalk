<?php

return [
    // AJAX polling is the default transport. Enable this only when a WebSocket
    // server and its broadcast worker are intentionally provisioned.
    'broadcast_enabled' => (bool) env('REALTIME_BROADCAST_ENABLED', false),
];

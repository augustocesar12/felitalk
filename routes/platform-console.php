<?php

use App\Models\PlatformAccessSession;
use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

Artisan::command('platform:grant {email}', function () {
    $user = User::where('email', $this->argument('email'))->firstOrFail();
    if (! $user->is_active) {
        $this->error('Ative a conta antes de conceder acesso.');

        return 1;
    }
    $user->forceFill(['is_platform_admin' => true])->save();
    PlatformAuditLog::create(['target_user_id' => $user->id, 'action' => 'super_admin.granted', 'metadata' => ['source' => 'console']]);
    $this->info('Super admin habilitado para '.$user->email.'. A senha foi preservada.');
});

Artisan::command('platform:revoke {email}', function () {
    $user = User::where('email', $this->argument('email'))->firstOrFail();
    $user->forceFill(['is_platform_admin' => false])->save();
    PlatformAccessSession::where('actor_id', $user->id)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => 'privilege_revoked']);
    PlatformAuditLog::create(['target_user_id' => $user->id, 'action' => 'super_admin.revoked', 'metadata' => ['source' => 'console']]);
    $this->info('Acesso de plataforma revogado.');
});

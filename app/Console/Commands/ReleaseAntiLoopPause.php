<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Messaging\AntiLoopPauseService;
use Illuminate\Console\Command;
use Throwable;

final class ReleaseAntiLoopPause extends Command
{
    protected $signature = 'governor:anti-loop-release
        {--organization= : Organization ID}
        {--instance= : WhatsApp instance ID}
        {--conversation= : Conversation ID}
        {--actor= : Active platform administrator ID}
        {--reason= : Audit reason}';

    protected $description = 'Release one anti-loop pause after operator review; does not resend suppressed messages.';

    public function handle(AntiLoopPauseService $pauses): int
    {
        $ids = [];
        foreach (['organization', 'instance', 'conversation', 'actor'] as $option) {
            $value = filter_var($this->option($option), FILTER_VALIDATE_INT);
            if ($value === false || $value <= 0) {
                $this->error('All scope and actor IDs are required.');

                return self::FAILURE;
            }
            $ids[$option] = $value;
        }

        $actor = User::query()->find($ids['actor']);
        if (! $actor) {
            $this->error('Actor not found.');

            return self::FAILURE;
        }

        try {
            $pauses->release($actor, $ids['organization'], $ids['instance'], $ids['conversation'], (string) $this->option('reason'));
        } catch (Throwable) {
            $this->error('Release rejected; verify scope, permissions, active pause and reason.');

            return self::FAILURE;
        }

        $this->info('Anti-loop pause released and audited. Other Governor policies remain in effect.');

        return self::SUCCESS;
    }
}

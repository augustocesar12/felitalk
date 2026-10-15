<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Messaging\GovernorConfigurationWriter;
use App\Services\Messaging\GovernorMode;
use App\Services\Messaging\GovernorPolicyId;
use Illuminate\Console\Command;
use Throwable;

final class ConfigureMessageGovernor extends Command
{
    protected $signature = 'governor:mode
        {scope : global, tenant, instance or policy}
        {mode : off, shadow or enforce}
        {--organization= : Required for tenant and instance; optional for global policy}
        {--instance= : Required for instance; optional for tenant policy}
        {--policy= : Required for policy (global, tenant or instance)}
        {--actor= : Active platform administrator user ID}
        {--reason= : Operational audit reason}';

    protected $description = 'Set a scoped Message Governor mode (platform operators only).';

    public function handle(GovernorConfigurationWriter $writer): int
    {
        $mode = GovernorMode::tryFrom((string) $this->argument('mode'));
        $policyName = $this->option('policy');
        $policy = $policyName === null ? null : GovernorPolicyId::tryFrom((string) $policyName);
        if (! $mode || ($policyName !== null && ! $policy)) {
            $this->error('Unknown mode or policy.');

            return self::FAILURE;
        }

        $actorId = filter_var($this->option('actor'), FILTER_VALIDATE_INT);
        $actor = $actorId ? User::query()->whereKey($actorId)->first() : null;
        if (! $actor) {
            $this->error('An existing platform administrator actor is required.');

            return self::FAILURE;
        }

        try {
            $writer->change(
                $actor,
                (string) $this->argument('scope'),
                $mode,
                (string) $this->option('reason'),
                $this->integerOption('organization'),
                $this->integerOption('instance'),
                $policy,
            );
        } catch (Throwable $exception) {
            $this->error('Governor mode was not changed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Governor mode saved and audited. Existing in-flight sends are not cancelled.');

        return self::SUCCESS;
    }

    private function integerOption(string $name): ?int
    {
        $value = $this->option($name);
        if ($value === null) {
            return null;
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT);

        return $integer === false ? 0 : $integer;
    }
}

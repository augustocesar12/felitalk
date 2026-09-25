<?php

namespace App\Http\Controllers;

use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Models\OrganizationLicense;
use App\Models\OrganizationOnboarding;
use App\Models\WhatsappInstance;
use App\Services\Mail\PlatformBrevoMailService;
use App\Services\Operations\MessagingOperationsReport;
use App\Services\Operations\ReadinessProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PlatformOperationsController extends Controller
{
    public function index(ReadinessProbe $probe, MessagingOperationsReport $report, PlatformBrevoMailService $mail): View
    {
        $readiness = $probe->run();
        $messaging = $report->counts((int) config('health.messaging.stale_message_minutes', 15));
        $failedJobsCount = DB::table('failed_jobs')->count();
        $summary = [
            'readiness' => $readiness['ready'],
            'messaging_attention' => array_sum($messaging),
            'failed_jobs' => $failedJobsCount,
            'channels_connected' => WhatsappInstance::query()->where('is_active', true)->where('status', 'connected')->count(),
            'channels_attention' => WhatsappInstance::query()->where('is_active', true)->where('status', '!=', 'connected')->count(),
            'email_configured' => $mail->isConfigured(),
        ];
        $overallStatus = ! $summary['readiness']
            ? 'critical'
            : (($summary['messaging_attention'] + $summary['failed_jobs'] + $summary['channels_attention']) > 0 ? 'attention' : 'operational');

        $channelStatuses = WhatsappInstance::query()
            ->select('provider', 'status', DB::raw('count(*) as total'))
            ->where('is_active', true)->groupBy('provider', 'status')->orderBy('provider')->orderBy('status')->get();
        $onboardingStatuses = OrganizationOnboarding::query()
            ->select('status', DB::raw('count(*) as total'))->groupBy('status')->orderBy('status')->get();
        $licenses = [
            'total' => OrganizationLicense::query()->count(),
            'valid' => OrganizationLicense::query()->where('valid_until', '>', now())->count(),
            'failed' => OrganizationLicense::query()->whereNotNull('last_failed_at')
                ->where(fn ($query) => $query->whereNull('last_validated_at')->orWhereColumn('last_failed_at', '>', 'last_validated_at'))
                ->count(),
        ];
        $failedEvents = DomainEvent::query()->with('organization:id,name')->where('status', 'failed')
            ->latest('updated_at')->limit(15)->get(['id', 'organization_id', 'conversation_id', 'type', 'status', 'updated_at']);
        $uncertainMessages = ConversationMessage::query()->with(['organization:id,name', 'whatsappInstance:id,provider'])
            ->where('direction', 'outbound')->where('payload->delivery_uncertain', true)
            ->latest('updated_at')->limit(15)
            ->get(['id', 'organization_id', 'conversation_id', 'whatsapp_instance_id', 'status', 'updated_at']);
        $failedJobs = DB::table('failed_jobs')->latest('failed_at')->limit(15)->get()->map(function (object $job): array {
            $payload = json_decode((string) $job->payload, true);

            return [
                'uuid' => substr((string) $job->uuid, 0, 8),
                'queue' => (string) $job->queue,
                'job' => class_basename((string) ($payload['displayName'] ?? 'Job não identificado')),
                'failed_at' => $job->failed_at,
            ];
        });
        $release = $this->releaseInformation();

        return view('platform.operations', compact('readiness', 'messaging', 'summary', 'overallStatus', 'channelStatuses',
            'onboardingStatuses', 'licenses', 'failedEvents', 'uncertainMessages', 'failedJobs', 'release'));
    }

    /** @return array{release: string, built_at: ?string, environment: string} */
    private function releaseInformation(): array
    {
        $data = [];
        $path = base_path('release.json');
        if (is_file($path)) {
            $data = json_decode((string) file_get_contents($path), true) ?: [];
        }

        return [
            'release' => substr((string) ($data['commit_sha'] ?? 'desenvolvimento'), 0, 12),
            'built_at' => $data['built_at'] ?? null,
            'environment' => (string) config('app.env'),
        ];
    }
}

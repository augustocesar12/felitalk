<?php

namespace App\Providers;

use App\Contracts\Meetings\MeetingProvider;
use App\Contracts\Messaging\MessagingConnectionProvider;
use App\Contracts\StorageQuotaResolver;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Observers\ContactObserver;
use App\Observers\ConversationMessageObserver;
use App\Observers\ConversationObserver;
use App\Services\AI\AIProviderRegistry;
use App\Services\AI\OpenAIProvider;
use App\Services\Meetings\FeliMeetApiAdapter;
use App\Services\Messaging\Adapters\EvolutionAdapter;
use App\Services\Messaging\Adapters\MetaCloudApiAdapter;
use App\Services\Messaging\DeterministicMessageGovernor;
use App\Services\Messaging\MessageGovernor;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Storage\ConfigStorageQuotaResolver;
use App\Services\WhatsApp\EvolutionGoProvisioningService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class, fn () => new TenantContext);
        $this->app->bind(MeetingProvider::class, FeliMeetApiAdapter::class);
        $this->app->bind(MessagingConnectionProvider::class, EvolutionGoProvisioningService::class);
        $this->app->bind(StorageQuotaResolver::class, ConfigStorageQuotaResolver::class);
        $this->app->bind(MessageGovernor::class, DeterministicMessageGovernor::class);
        $this->app->singleton(AIProviderRegistry::class, fn ($app) => new AIProviderRegistry([$app->make(OpenAIProvider::class)]));
        $this->app->bind(MessagingProviderRegistry::class, fn ($app) => new MessagingProviderRegistry([
            $app->make(EvolutionAdapter::class),
            $app->make(MetaCloudApiAdapter::class),
        ]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            $sample = request()->attributes->get('sync_measurement');
            if ($sample) {
                $sample->queries++;
                $sample->db_ms += $query->time;
            }
        });
        Contact::observe(ContactObserver::class);
        Conversation::observe(ConversationObserver::class);
        ConversationMessage::observe(ConversationMessageObserver::class);
        Paginator::useBootstrapFive();
    }
}

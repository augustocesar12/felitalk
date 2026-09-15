<?php

namespace App\Providers;

use App\Contracts\Meetings\MeetingProvider;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Observers\ContactObserver;
use App\Observers\ConversationMessageObserver;
use App\Observers\ConversationObserver;
use App\Services\Meetings\FeliMeetApiAdapter;
use App\Services\Messaging\Adapters\EvolutionAdapter;
use App\Services\Messaging\Adapters\MetaCloudApiAdapter;
use App\Services\Messaging\MessagingProviderRegistry;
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
        $this->app->singleton(MessagingProviderRegistry::class, fn ($app) => new MessagingProviderRegistry([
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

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
use Illuminate\Pagination\Paginator;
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
        Contact::observe(ContactObserver::class);
        Conversation::observe(ConversationObserver::class);
        ConversationMessage::observe(ConversationMessageObserver::class);
        Paginator::useBootstrapFive();
    }
}

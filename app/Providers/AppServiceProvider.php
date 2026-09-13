<?php

namespace App\Providers;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Observers\ConversationMessageObserver;
use App\Observers\ConversationObserver;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Conversation::observe(ConversationObserver::class);
        ConversationMessage::observe(ConversationMessageObserver::class);
        Paginator::useBootstrapFive();
    }
}

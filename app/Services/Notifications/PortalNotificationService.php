<?php

namespace App\Services\Notifications;

use App\Models\User;
use App\Notifications\PortalAlertNotification;
use Illuminate\Support\Collection;

class PortalNotificationService
{
    /**
     * @param  iterable<int, User>  $users
     */
    public function notifyUsers(
        iterable $users,
        string $title,
        string $message,
        ?string $url = null,
        string $category = 'operacional',
        string $tone = 'blue',
        array $meta = [],
    ): void {
        $collection = $users instanceof Collection ? $users : collect($users);

        $collection
            ->filter(fn ($user) => $user instanceof User && $user->is_active)
            ->unique('id')
            ->each(fn (User $user) => $user->notify(
                new PortalAlertNotification($title, $message, $url, $category, $tone, $meta)
            ));
    }
}

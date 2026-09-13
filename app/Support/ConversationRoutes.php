<?php

namespace App\Support;

class ConversationRoutes
{
    public static function url(string $name, mixed $parameters = []): string
    {
        $grant = request()->attributes->get('embed_grant');
        if ($grant) {
            $parameters = is_array($parameters) ? $parameters : [$parameters];

            return route('embed.'.$name, ['embedSession' => $grant->id, ...$parameters]);
        }

        return route($name, $parameters);
    }
}

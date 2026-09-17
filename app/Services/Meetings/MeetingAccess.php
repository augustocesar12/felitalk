<?php

namespace App\Services\Meetings;

use App\Models\Organization;

final class MeetingAccess
{
    public function enabled(Organization $organization): bool
    {
        return (bool) config('felimeet.enabled')
            && (($organization->settings ?? [])['feature.felimeet.enabled'] ?? false) === true
            && $organization->hasFeature('felimeet');
    }
}

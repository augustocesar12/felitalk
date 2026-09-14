<?php

namespace App\Contracts\Meetings;

use App\Data\Meetings\CreateMeetingDTO;
use App\Data\Meetings\MeetingDTO;
use App\Data\Meetings\MeetingInviteDTO;

interface MeetingProvider
{
    public function create(CreateMeetingDTO $meeting): MeetingDTO;

    public function get(string $meetingId): MeetingDTO;

    public function invite(string $meetingId, MeetingInviteDTO $invite): MeetingInviteDTO;

    public function end(string $meetingId): MeetingDTO;
}

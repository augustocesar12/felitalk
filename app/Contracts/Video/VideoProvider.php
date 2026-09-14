<?php

namespace App\Contracts\Video;

use App\Models\VideoParticipant;
use App\Models\VideoRoom;

interface VideoProvider
{
    /** @return array{provider_room_name:string, metadata?:array<string, mixed>} */
    public function createRoom(VideoRoom $room): array;

    /** @return array{token:string, expires_at:\DateTimeInterface} */
    public function issueParticipantToken(VideoRoom $room, VideoParticipant $participant): array;

    public function endRoom(VideoRoom $room): void;
}

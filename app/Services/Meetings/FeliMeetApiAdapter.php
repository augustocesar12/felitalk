<?php

namespace App\Services\Meetings;

use App\Contracts\Meetings\MeetingProvider;
use App\Data\Meetings\CreateMeetingDTO;
use App\Data\Meetings\MeetingDTO;
use App\Data\Meetings\MeetingInviteDTO;
use App\Exceptions\MeetingProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;

final class FeliMeetApiAdapter implements MeetingProvider
{
    public function create(CreateMeetingDTO $meeting): MeetingDTO
    {
        return $this->meeting($this->send('POST', '/api/v1/meetings', $meeting->toArray(),
            (string) ($meeting->metadata['idempotency_key'] ?? '')));
    }

    public function get(string $meetingId): MeetingDTO
    {
        return $this->meeting($this->send('GET', '/api/v1/meetings/'.rawurlencode($meetingId)));
    }

    public function invite(string $meetingId, MeetingInviteDTO $invite): MeetingInviteDTO
    {
        return $this->meetingInvite($this->send(
            'POST',
            '/api/v1/meetings/'.rawurlencode($meetingId).'/invitations',
            $invite->toArray(),
        ));
    }

    public function end(string $meetingId): MeetingDTO
    {
        return $this->meeting($this->send('POST', '/api/v1/meetings/'.rawurlencode($meetingId).'/end'));
    }

    /** @param array<string, mixed> $payload */
    private function send(string $method, string $path, array $payload = [], string $idempotencyKey = ''): array
    {
        if (! config('felimeet.enabled')) {
            throw new MeetingProviderException('FeliMeet integration is disabled.');
        }

        try {
            $request = $this->request()->withHeaders(['X-Correlation-ID' => (string) (request()?->attributes->get('correlation_id') ?: Str::uuid())]);
            if ($idempotencyKey !== '') {
                $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
            }
            $response = $request->send($method, $path, $payload === [] ? [] : ['json' => $payload]);
            $response->throw();
            $data = $response->json();

            if (! is_array($data)) {
                throw new MeetingProviderException('FeliMeet returned an invalid JSON payload.');
            }

            return $data;
        } catch (ConnectionException|RequestException $exception) {
            throw new MeetingProviderException('FeliMeet is temporarily unavailable.', previous: $exception);
        } catch (MeetingProviderException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new MeetingProviderException('FeliMeet request failed.', previous: $exception);
        }
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('felimeet.base_url'), '/'))
            ->acceptJson()
            ->asJson()
            ->withBasicAuth((string) config('felimeet.client_id'), (string) config('felimeet.client_secret'))
            ->timeout((int) config('felimeet.timeout', 5))
            ->connectTimeout((int) config('felimeet.connect_timeout', 2));
    }

    private function meeting(array $data): MeetingDTO
    {
        try {
            return MeetingDTO::fromArray($data);
        } catch (UnexpectedValueException $exception) {
            throw new MeetingProviderException('FeliMeet returned an invalid meeting payload.', previous: $exception);
        }
    }

    private function meetingInvite(array $data): MeetingInviteDTO
    {
        try {
            return MeetingInviteDTO::fromArray($data);
        } catch (UnexpectedValueException $exception) {
            throw new MeetingProviderException('FeliMeet returned an invalid invitation payload.', previous: $exception);
        }
    }
}

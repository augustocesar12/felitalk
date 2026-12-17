<?php

namespace App\Http\Controllers;

use App\Models\AssistantChannel;
use App\Models\Organization;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantConnection;
use App\Services\Assistant\AssistantEnvelope;
use App\Services\Assistant\AssistantLimits;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AssistantSetupController extends Controller
{
    private function org(Request $request, AssistantAccess $access): Organization
    {
        $user = $request->user();
        abort_unless($user?->is_active && $user->isAdmin() && $user->organization && $access->entitled($user->organization), 403);

        return $user->organization;
    }

    public function show(Request $request, AssistantAccess $access)
    {
        $org = $this->org($request, $access);
        $configuration = DB::table('assistant_configurations')->where('organization_id', $org->id)->first();
        $channels = AssistantChannel::query()->where(fn ($q) => $q->where(fn ($q) => $q->where('name', 'assistant-central')->whereNull('organization_id'))
            ->orWhere('organization_id', $org->id))->get();
        $channel = $channels->firstWhere('id', $configuration?->assistant_channel_id);
        $groups = DB::table('assistant_groups')->where('organization_id', $org->id)->where('assistant_channel_id', $channel?->id)->get();
        $users = DB::table('assistant_user_links')->where('organization_id', $org->id)->where('assistant_channel_id', $channel?->id)->get();

        return view('assistant.setup', compact('configuration', 'channels', 'channel', 'groups', 'users'));
    }

    public function select(Request $request, AssistantAccess $access)
    {
        $org = $this->org($request, $access);
        $data = $request->validate(['mode' => ['required', 'in:shared,dedicated']]);
        $channel = $data['mode'] === 'shared'
            ? AssistantChannel::query()->where('name', 'assistant-central')->where('mode', 'shared')->whereNull('organization_id')->first()
            : AssistantChannel::query()->where('organization_id', $org->id)->where('mode', 'dedicated')->first();
        if (! $channel || ! $access->usableChannel($channel)) {
            throw ValidationException::withMessages(['mode' => 'Canal indisponível ou não autorizado.']);
        }
        DB::transaction(function () use ($org, $channel): void {
            Organization::query()->whereKey($org->id)->lockForUpdate()->firstOrFail();
            $config = DB::table('assistant_configurations')->where('organization_id', $org->id)->first();
            if ($config && (int) $config->assistant_channel_id === (int) $channel->id) {
                return;
            }
            if ($config && $config->enabled) {
                throw ValidationException::withMessages(['mode' => 'Desative o assistente antes de trocar o canal.']);
            }
            $workspace = $config?->assistant_workspace_id ?? DB::table('assistant_workspaces')->insertGetId([
                'organization_id' => $org->id, 'name' => 'Produção de pizzas', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('assistant_configurations')->updateOrInsert(['organization_id' => $org->id], [
                'assistant_channel_id' => $channel->id, 'assistant_workspace_id' => $workspace,
                'enabled' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('assistant_sessions')->where('organization_id', $org->id)->delete();
        }, 3);

        return back()->with('success', 'Canal selecionado. Autorize o grupo e os participantes.');
    }

    public function dedicated(Request $request, AssistantAccess $access, AssistantConnection $connection)
    {
        $org = $this->org($request, $access);
        $channel = $connection->dedicated($org->id);
        if ($connection->refresh($channel)) {
            return back()->with('success', 'Número exclusivo conectado. Selecione o canal no painel.');
        }

        return back()->with('assistant_qr', $connection->qr($channel));
    }

    public function configure(Request $request, AssistantAccess $access, AssistantLimits $limits)
    {
        $org = $this->org($request, $access);
        $data = $request->validate([
            'action' => ['required', 'in:add_group,add_user,revoke_group,revoke_user,enable,disable'],
            'jid' => ['nullable', 'string', 'max:100'], 'role' => ['nullable', 'in:participant,reviewer'],
            'id' => ['nullable', 'integer', 'min:1'],
        ]);
        try {
            DB::transaction(function () use ($org, $data, $access, $limits): void {
                $config = DB::table('assistant_configurations')->where('organization_id', $org->id)->lockForUpdate()->first();
                abort_unless($config, 409);
                $channel = AssistantChannel::query()->findOrFail($config->assistant_channel_id);
                if ($data['action'] === 'disable') {
                    DB::table('assistant_configurations')->where('id', $config->id)->update(['enabled' => false, 'updated_at' => now()]);
                    DB::table('assistant_sessions')->where('organization_id', $org->id)->delete();

                    return;
                }
                abort_unless($access->configuration($org->id, $channel, false), 403);
                $scope = ['organization_id' => $org->id, 'assistant_channel_id' => $channel->id];
                $groups = DB::table('assistant_groups')->where($scope);
                $users = DB::table('assistant_user_links')->where($scope);
                if ($data['action'] === 'enable') {
                    $groupCount = (clone $groups)->where('is_active', true)->count();
                    $userCount = (clone $users)->where('is_active', true)->count();
                    if (! $groupCount || ! $userCount || $groupCount > $limits->limit($org->id, 'assistant_groups', 'max_groups')
                        || $userCount > $limits->limit($org->id, 'assistant_users', 'max_users')) {
                        throw ValidationException::withMessages(['action' => 'Autorize o grupo e os participantes dentro dos limites do plano.']);
                    }
                    DB::table('assistant_configurations')->where('id', $config->id)->update(['enabled' => true, 'updated_at' => now()]);

                    return;
                }
                if ($data['action'] === 'revoke_group' || $data['action'] === 'revoke_user') {
                    $query = $data['action'] === 'revoke_group' ? $groups : $users;
                    $query->where('id', $data['id'] ?? 0)->update(['is_active' => false, 'updated_at' => now()]);
                    DB::table('assistant_sessions')->where('organization_id', $org->id)->delete();

                    return;
                }
                $group = $data['action'] === 'add_group';
                $jid = $group ? AssistantEnvelope::groupJid($data['jid'] ?? null) : AssistantEnvelope::userJid($data['jid'] ?? null);
                if (! $jid || $jid === $channel->bot_jid) {
                    throw ValidationException::withMessages(['jid' => 'Informe o JID exato validado no Evolution.']);
                }
                $query = $group ? $groups : $users;
                $column = $group ? 'chat_jid' : 'sender_jid';
                $row = (clone $query)->where($column, $jid)->first();
                $limit = $group ? $limits->limit($org->id, 'assistant_groups', 'max_groups')
                    : $limits->limit($org->id, 'assistant_users', 'max_users');
                if (! $row?->is_active && (clone $query)->where('is_active', true)->count() >= $limit) {
                    throw ValidationException::withMessages(['jid' => 'Limite de vínculos atingido.']);
                }
                $values = ['is_active' => true, 'updated_at' => now()];
                if (! $group) {
                    $values['role'] = $data['role'] ?? 'participant';
                }
                if ($row) {
                    $query->where('id', $row->id)->update($values);
                } else {
                    DB::table($group ? 'assistant_groups' : 'assistant_user_links')->insert([...$scope, $column => $jid, 'created_at' => now(), ...$values]);
                }
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['jid' => 'Vínculo indisponível para este canal.']);
        }

        return back()->with('success', 'Configuração atualizada.');
    }
}

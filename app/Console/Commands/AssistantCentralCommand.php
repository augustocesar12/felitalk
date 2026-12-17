<?php

namespace App\Console\Commands;

use App\Models\AssistantChannel;
use App\Services\Assistant\AssistantConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class AssistantCentralCommand extends Command
{
    protected $signature = 'assistant:central {--remote-id= : ID da instância Evolution dedicada ao assistente}';

    protected $description = 'Importa ou verifica o número central já conectado; não cria nem altera instâncias de atendimento.';

    public function handle(AssistantConnection $connection): int
    {
        $lock = Cache::lock('assistant:central:setup', 180);
        if (! $lock->get()) {
            return self::FAILURE;
        }
        try {
            $channel = AssistantChannel::query()->where('name', 'assistant-central')->first();
            if (! $channel) {
                $remote = (string) $this->option('remote-id');
                if (! preg_match('/^[A-Za-z0-9_-]{1,150}$/D', $remote)) {
                    $this->error('Informe o ID remoto da instância central previamente criada.');

                    return self::FAILURE;
                }
                $token = $this->secret('Token próprio da instância central (não será exibido)');
                if (blank($token)) {
                    return self::FAILURE;
                }
                $channel = new AssistantChannel(['public_id' => (string) Str::uuid(), 'mode' => 'shared', 'name' => 'assistant-central',
                    'remote_instance_id' => $remote, 'provider_token' => $token, 'status' => 'not_configured', 'is_active' => false]);
            } elseif ($this->option('remote-id') && $channel->remote_instance_id !== $this->option('remote-id')) {
                $this->error('Canal central já existe; substituição não permitida automaticamente.');

                return self::FAILURE;
            }
            if ($channel->mode !== 'shared' || $channel->organization_id !== null || ! $connection->refresh($channel)) {
                $this->error('Instância central não autenticada. Conecte o número no Evolution antes de importar.');

                return self::FAILURE;
            }
            $this->info('Número central verificado. Configure somente a instância central para este webhook:');
            $this->line($connection->webhook($channel));
            $this->warn('Habilite eventos de grupo e MESSAGE no Evolution central. Mantenha processamento desligado enquanto testa o contrato.');

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error('Importação bloqueada. Verifique conexão, credenciais e ausência de conflito com canais existentes.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}

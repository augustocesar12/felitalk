<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class GuidedGroupIntake
{
    public const STAGE = 'group_intake';

    private const SERVICE_MENU_LIMIT = 12;

    public function __construct(private readonly GuidedMessageInterpreter $interpreter) {}

    public function candidate(string $text): bool
    {
        $text = $this->normalize($text);

        return $this->interpreter->isSchedulingRequest($text)
            && (bool) preg_match('/\b(?:e|dois|duas|tres|quatro|cinco|nos dois)\b/u', $text);
    }

    public function explicitGroup(string $text): bool
    {
        $text = $this->normalize($text);

        return (bool) preg_match('/\b(?:para|pra) mim\b.*\be\b.*\b(?:meu|minha|meus|minhas|para|pra)\b|\b(?:dois|duas|tres|quatro|cinco|seis|sete|oito|nove|dez)\s+(?:cortes|agendamentos|reservas|horarios)\b/u', $text);
    }

    public function startStructured(array $proposal, string $text, array $catalog, int $messageId): ?array
    {
        if (! app(GuidedGroupSemantics::class)->supported($proposal, $text)) {
            return null;
        }
        $requests = [];
        foreach ($proposal['requests'] as $index => $item) {
            $query = $this->normalize($item['beneficiary_query']);
            $type = in_array($query, ['mim', 'eu', 'para mim', 'pra mim'], true) ? 'self' : 'unspecified';
            $label = $type === 'self' ? 'você' : 'pessoa '.($index + 1);
            $relatives = ['meu pai' => 'seu pai', 'minha mae' => 'sua mãe', 'meu irmao' => 'seu irmão',
                'minha irma' => 'sua irmã', 'meu filho' => 'seu filho', 'minha filha' => 'sua filha',
                'meu marido' => 'seu marido', 'minha esposa' => 'sua esposa'];
            $relative = preg_replace('/^(?:(?:para|pra) )?(?:o |a )?/', '', $query);
            if (isset($relatives[$relative])) {
                $type = 'third_party';
                $label = $relatives[$relative];
            }
            $suggested = [];
            foreach ($item['service_queries'] as $serviceQuery) {
                $service = $this->interpreter->service($serviceQuery, $catalog);
                $service = $service ? $this->catalogItem($service) : null;
                if ($service === null) {
                    $suggested = [];
                    break;
                }
                $suggested[(string) $service['id']] = $service;
            }
            $entry = $this->request($messageId, $index + 1, $type, $label, array_values($suggested));
            // All semantic hints are unconfirmed. No IDs or dates come from AI.
            $entry['semantic_hints'] = [
                'beneficiary_query' => $item['beneficiary_query'],
                'service_queries' => $item['service_queries'],
                'professional_query' => $item['professional_query'] ?? null,
                'date_expression' => $item['date_expression'] ?? null,
                'period' => $item['period'] ?? null,
            ];
            $requests[] = $entry;
        }

        return $this->draft($requests, $text, $catalog, $messageId, [
            'same_day' => $proposal['same_day'] ?? null,
            'time_relationship' => $proposal['time_relationship'] ?? null,
        ]);
    }

    /** A deliberately bounded intake: no customer creation or appointment writes. */
    public function start(string $text, array $catalog, int $messageId): ?array
    {
        $normalized = $this->normalize($text);
        $requests = [];
        // Only inherit a service when the utterance explicitly shares it.
        if (preg_match('/^(.+?)\b(?:para|pra) mim e (?:para |pra )?(?:o |a )?meu (pai|irmao|filho|marido)\b|^(.+?)\b(?:para|pra) mim e (?:para |pra )?(?:a )?minha (mae|irma|filha|esposa)\b/u', $normalized, $matches)) {
            $tail = substr($normalized, strlen($matches[0]));
            if (preg_match('/\b(?:e|mais|para|pra)\b/u', $tail)) {
                return null;
            }
            $prefix = ($matches[1] ?? '') !== '' ? $matches[1] : $matches[3];
            $relative = ($matches[2] ?? '') !== '' ? $matches[2] : $matches[4];
            $services = $this->services($prefix, $catalog);
            $labels = ['pai' => 'seu pai', 'mae' => 'sua mãe', 'irmao' => 'seu irmão', 'irma' => 'sua irmã',
                'filho' => 'seu filho', 'filha' => 'sua filha', 'marido' => 'seu marido', 'esposa' => 'sua esposa'];
            // Confirm the inferred services separately for each person.
            $requests = [
                $this->request($messageId, 1, 'self', 'você', $services),
                $this->request($messageId, 2, 'third_party', $labels[$relative], $services),
            ];
        } elseif (preg_match('/\b(?:para|pra) mim e (?:para |pra )?(?:meus|minhas) (dois|duas|tres|quatro|cinco) (filhos|filhas)\b/u', $normalized, $matches)) {
            $tail = substr($normalized, strpos($normalized, $matches[0]) + strlen($matches[0]));
            if (preg_match('/\b(?:e|mais|para|pra)\b/u', $tail)) {
                return null;
            }
            $count = ['dois' => 2, 'duas' => 2, 'tres' => 3, 'quatro' => 4, 'cinco' => 5][$matches[1]];
            $requests[] = $this->request($messageId, 1, 'self', 'você', []);
            for ($i = 1; $i <= $count; $i++) {
                $requests[] = $this->request($messageId, $i + 1, 'third_party', ($matches[2] === 'filhas' ? 'sua filha ' : 'seu filho ').$i, []);
            }
        } elseif (($count = $this->requestedQuantity($normalized)) !== null) {
            for ($i = 1; $i <= $count; $i++) {
                $requests[] = $this->request($messageId, $i, 'unspecified', 'pessoa '.$i, []);
            }
        } elseif (! preg_match('/\b(?:meu|minha|meus|minhas|para|pra)\b.*\be\b|\be\b.*\b(?:meu|minha|meus|minhas|para|pra)\b/u', $normalized)) {
            $services = $this->services($text, $catalog);
            if (count($services) > 1) {
                $requests[] = $this->request($messageId, 1, 'self', 'você', $services);
            }
        }
        if ($requests === []) {
            return null;
        }

        return $this->draft($requests, $text, $catalog, $messageId);
    }

    private function draft(array $requests, string $text, array $catalog, int $messageId, array $hints = []): array
    {
        return [
            'stage' => self::STAGE,
            'group' => [
                'schema_version' => 1,
                'status' => 'collecting',
                'source_message_id' => $messageId,
                'source_text' => mb_substr($text, 0, 1000),
                'semantic_hints' => $hints,
                'same_day' => count($requests) === 1 ? true : null,
                'shared_date' => null,
                'active_index' => 0,
                'step' => count($requests) === 1 ? 'shared_date' : 'same_day',
                'requests' => $requests,
                'catalog' => array_values(array_filter(array_map($this->catalogItem(...), $catalog))),
            ],
        ];
    }

    /** @return array{reply:string,handoff:bool} */
    public function advance(array &$state, string $text, CarbonImmutable $receivedAt, array $catalogSuggestions = []): array
    {
        $group = &$state['group'];
        $answer = $this->normalize($text);
        if (in_array($group['status'], ['booking_pending', 'confirmed'], true) || isset($group['booking_attempt'])) {
            return ['reply' => 'A reserva está em revisão ou já foi registrada. A equipe precisa tratar qualquer alteração.', 'handoff' => true];
        }
        if (in_array($answer, ['cancelar', 'sair', 'desistir'], true)) {
            $group['status'] = 'cancelled';
            $state['stage'] = 'idle';

            return ['reply' => 'Tudo bem, cancelei a solicitação. Nenhum horário foi reservado.', 'handoff' => false];
        }
        if ($group['status'] !== 'collecting') {
            return ['reply' => 'Sua solicitação está com a equipe. Nenhum horário foi confirmado automaticamente.', 'handoff' => true];
        }

        if (($group['dynamic_edits_enabled'] ?? false) === true) {
            $edit = $this->edit($group, $text, $receivedAt);
            if ($edit !== null) {
                return $edit;
            }
        }

        if ($group['step'] === 'same_day') {
            if (preg_match('/^(?:nao|dias diferentes|datas diferentes|cada um em um dia)\b/u', $answer)) {
                $group['same_day'] = false;
                $group['step'] = 'service';
            } elseif (preg_match('/^(?:sim|mesmo dia|no mesmo dia|juntos|pode ser)\b/u', $answer)) {
                $group['same_day'] = true;
                $group['step'] = 'shared_date';
                if ($date = $this->singleDate($text, $receivedAt)) {
                    $group['shared_date'] = $date;
                    $group['step'] = 'service';
                }
            } else {
                return $this->prompt($state);
            }
        } elseif ($group['step'] === 'shared_date') {
            $date = $this->singleDate($text, $receivedAt);
            if ($date === null) {
                return $this->prompt($state);
            }
            $group['shared_date'] = $date;
            $group['step'] = 'service';
        } elseif ($group['step'] === 'relationship') {
            $relationship = match (trim($answer, '!.?')) {
                '1', 'um depois do outro', 'em sequencia', 'consecutivos' => 'consecutive',
                '2', 'ao mesmo tempo', 'simultaneos', 'mesmo horario' => 'simultaneous',
                '3', 'independentes', 'qualquer horario', 'horarios independentes' => 'independent',
                default => null,
            };
            if ($relationship === null) {
                return $this->prompt($state);
            }
            if ($relationship === 'simultaneous' && collect($group['requests'])->contains(fn (array $entry) => count($entry['services']) > 1)) {
                return ['reply' => 'Há pessoas com mais de um serviço. Para esta consulta, escolha 1 — em sequência, ou 3 — horários independentes.', 'handoff' => false];
            }
            $group['time_relationship'] = $relationship;
            $this->finish($group);
        } elseif ($group['step'] === 'beneficiary_name') {
            $name = trim($text, " \t\n\r\0\x0B.!?");
            if (mb_strlen($name) < 3 || mb_strlen($name) > 150
                || ! preg_match("/^[\p{L}][\p{L} .'-]+$/u", $name)
                || in_array($this->normalize($name), ['sim', 'nao', 'nao sei', 'confirmar', 'amanha', 'hoje'], true)) {
                return $this->prompt($state);
            }
            $group['requests'][$group['active_index']]['beneficiary']['declared_name'] = $name;
            $this->nextIdentity($group);
        } elseif ($group['step'] === 'service') {
            $request = &$group['requests'][$group['active_index']];
            // A standalone rejection before a comma is conversational, not a service.
            // Keep the remaining text intact so unknown services still block selection.
            $serviceAnswer = preg_replace('/^nao\s*[,;:]\s*/u', '', $answer, 1);
            $numbered = preg_match('/^\d+(?:\s*(?:,|e|\+)\s*\d+)*$/u', $serviceAnswer) === 1;
            $services = in_array(trim($answer, '!.?'), ['sim', 'isso', 'confirmo', 'pode ser'], true)
                ? $request['suggested_services']
                : ($numbered ? $this->numberedServices($serviceAnswer, $group['catalog']) : $this->services($serviceAnswer, $group['catalog']));
            if ($services === []) {
                // Suggestions are explicitly confirmed by the customer on a later turn.
                if (! $numbered && $catalogSuggestions !== [] && ! in_array(trim($answer, '!.?'), ['sim', 'isso', 'confirmo', 'pode ser', 'nao'], true)) {
                    $request['suggested_services'] = $catalogSuggestions;
                    $request['ai_catalog_suggested'] = true;
                }

                return $this->prompt($state);
            }
            $request['services'] = $services;
            if ($group['same_day']) {
                $request['date'] = $group['shared_date'];
                $this->next($group);
            } elseif (! empty($request['date']) && ($group['dynamic_edits_enabled'] ?? false) === true) {
                $this->next($group);
            } else {
                $group['step'] = 'individual_date';
            }
        } elseif ($group['step'] === 'individual_date') {
            $date = $this->singleDate($text, $receivedAt);
            if ($date === null) {
                return $this->prompt($state);
            }
            $group['requests'][$group['active_index']]['date'] = $date;
            $this->next($group);
        }

        return $this->prompt($state);
    }

    /** @return array{reply:string,handoff:bool} */
    public function prompt(array $state): array
    {
        $group = $state['group'];
        $request = $group['requests'][$group['active_index']] ?? null;
        $reply = match ($group['step']) {
            'same_day' => 'Entendi, vamos organizar um atendimento por vez. Vocês preferem marcar para o mesmo dia?',
            'shared_date' => 'Qual dia você prefere?',
            'service' => $this->servicePrompt($request, $group['catalog']),
            'individual_date' => 'Qual dia você prefere para '.$request['beneficiary']['label'].'?',
            'beneficiary_name' => 'Qual é o nome de '.$request['beneficiary']['label'].' para a equipe identificar o cadastro correto?',
            'relationship' => "Como prefere organizar os horários?\n1. Um depois do outro\n2. Ao mesmo tempo (um serviço por pessoa)\n3. Horários independentes",
            'complete' => $this->summary($group),
            default => 'Vou encaminhar sua solicitação para a equipe.',
        };

        return ['reply' => $reply, 'handoff' => $group['step'] === 'complete'];
    }

    private function servicePrompt(array $request, array $catalog): string
    {
        $suggested = $request['suggested_services'] !== [];
        $question = $suggested
            ? 'Para '.$request['beneficiary']['label'].', posso considerar '.$this->names($request['suggested_services']).'?'
            : 'Qual serviço ou quais serviços você deseja para '.$request['beneficiary']['label'].'?';

        $options = array_values(array_slice($catalog, 0, self::SERVICE_MENU_LIMIT));
        if ($options === []) {
            return $question."\n\nNão encontrei serviços no catálogo. Digite ATENDENTE para receber ajuda.";
        }

        $lines = [];
        foreach ($options as $index => $service) {
            $lines[] = ($index + 1).'. '.$service['name'];
        }
        $instructions = $suggested ? 'Responda SIM para aceitar a sugestão, ou escolha ' : 'Escolha ';
        $instructions .= 'pelo número ou nome do serviço. Para mais de um, informe os números separados por vírgula.';
        if (count($catalog) > self::SERVICE_MENU_LIMIT) {
            $instructions .= ' Para outros serviços, informe o nome completo.';
        }

        return $question."\n\n*Serviços disponíveis:*\n".implode("\n", $lines)."\n\n".$instructions;
    }

    private function numberedServices(string $answer, array $catalog): array
    {
        $options = array_values(array_slice($catalog, 0, self::SERVICE_MENU_LIMIT));
        $numbers = preg_split('/\s*(?:,|e|\+)\s*/u', $answer) ?: [];
        if ($numbers === [] || count($numbers) > 5) {
            return [];
        }
        $selected = [];
        foreach ($numbers as $number) {
            $index = (int) $number - 1;
            $item = isset($options[$index]) ? $this->catalogItem($options[$index]) : null;
            if ($item === null || isset($selected[(string) $item['id']])) {
                return [];
            }
            $selected[(string) $item['id']] = $item;
        }

        return array_values($selected);
    }

    /** Explicit, target-scoped edits while collecting; never modifies a booking. */
    private function edit(array &$group, string $text, CarbonImmutable $receivedAt): ?array
    {
        $answer = $this->normalize($text);
        if (! preg_match('/^(?:alterar|mudar|trocar|retirar|remover|tirar|adicionar|incluir|na verdade|meu pai|minha mae)\b/u', $answer)) {
            return null;
        }
        $matches = [];
        foreach ($group['requests'] as $index => $entry) {
            $label = $this->normalize($entry['beneficiary']['label']);
            $aliases = [$label, $this->normalize((string) ($entry['beneficiary']['declared_name'] ?? ''))];
            if ($entry['beneficiary']['type'] === 'self') {
                $aliases = [...$aliases, 'mim', 'para mim'];
            } else {
                $aliases[] = preg_replace('/^(seu|sua) /', '', $label);
            }
            foreach ($aliases as $alias) {
                if ($alias !== '' && preg_match('/(?<![a-z0-9])'.preg_quote($alias, '/').'(?![a-z0-9])/u', $answer)) {
                    $matches[$index] = true;
                }
            }
        }
        // Explicit ordinal is useful for unnamed requests. Never infer a target from active_index.
        if (preg_match('/\bpessoa\s+([1-6])\b/u', $answer, $ordinal)) {
            foreach ($group['requests'] as $index => $entry) {
                if ($entry['beneficiary']['label'] === 'pessoa '.$ordinal[1]) {
                    $matches[$index] = true;
                }
            }
        }
        if (count($matches) !== 1) {
            return ['reply' => 'Qual pessoa deseja alterar? Informe o beneficiário e a mudança em uma mensagem.', 'handoff' => false];
        }
        $index = array_key_first($matches);
        if (preg_match('/^(?:retirar|remover|tirar)\b/u', $answer)) {
            if ($this->interpreter->service($text, $group['catalog']) !== null) {
                return ['reply' => 'Deseja retirar somente o serviço ou toda a solicitação dessa pessoa? Informe explicitamente.', 'handoff' => false];
            }
            if (count($group['requests']) === 1) {
                return ['reply' => 'Resta somente uma solicitação. Digite CANCELAR para abandonar o rascunho.', 'handoff' => false];
            }
            array_splice($group['requests'], $index, 1);
        } elseif ($date = $this->singleDate($text, $receivedAt)) {
            $group['requests'][$index]['date'] = $date;
            // A single-person edit must not silently change any other date.
            $group['same_day'] = false;
            $group['shared_date'] = null;
        } elseif (preg_match('/^(?:adicionar|incluir|alterar|mudar|trocar)\b/u', $answer)) {
            $service = $this->interpreter->service($text, $group['catalog']);
            $item = $service ? $this->catalogItem($service) : null;
            if ($item === null) {
                return ['reply' => 'Qual serviço deseja alterar? Informe um serviço do catálogo e o beneficiário.', 'handoff' => false];
            }
            $entry = &$group['requests'][$index];
            $current = $entry['services'] ?: $entry['suggested_services'];
            $entry['suggested_services'] = preg_match('/^(?:adicionar|incluir)\b/u', $answer)
                ? array_values(array_column([...$current, $item], null, 'id'))
                : [$item];
            $entry['services'] = [];
            $entry['status'] = 'pending';
        } else {
            return ['reply' => 'Informe uma nova data ou serviço para a pessoa escolhida.', 'handoff' => false];
        }

        // Revisit only unfinished requests. Already collected fields remain intact.
        foreach ($group['requests'] as $i => $entry) {
            if ($entry['services'] === [] || empty($entry['date'])) {
                $group['active_index'] = $i;
                $group['step'] = $entry['services'] === [] ? 'service' : 'individual_date';

                return ['reply' => 'Atualizei a solicitação. '.$this->prompt(['group' => $group])['reply'], 'handoff' => false];
            }
        }
        $group['active_index'] = count($group['requests']) - 1;
        $this->next($group);
        $turn = $this->prompt(['group' => $group]);
        $turn['reply'] = 'Atualizei a solicitação. '.$turn['reply'];

        return $turn;
    }

    private function requestedQuantity(string $text): ?int
    {
        $counts = ['dois' => 2, 'duas' => 2, 'tres' => 3, 'quatro' => 4, 'cinco' => 5];
        $tokens = preg_split('/[^a-z0-9]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $quantity = null;
        foreach ($tokens as $index => $token) {
            if (! isset($counts[$token]) || ! in_array($tokens[$index + 1] ?? '', ['cortes', 'agendamentos', 'reservas', 'horarios'], true)) {
                continue;
            }
            if ($quantity !== null) {
                return null;
            }
            $quantity = $counts[$token];
        }

        return $quantity;
    }

    private function singleDate(string $text, CarbonImmutable $receivedAt): ?string
    {
        if (preg_match('/\b(?:ou|nao|talvez|e)\b/u', $this->normalize($text))) {
            return null;
        }

        return $this->interpreter->dateAnswer($text, $receivedAt);
    }

    private function next(array &$group): void
    {
        $group['requests'][$group['active_index']]['status'] = 'collected';
        $group['active_index']++;
        if (($group['dynamic_edits_enabled'] ?? false) === true) {
            foreach ($group['requests'] as $i => $entry) {
                if ($entry['services'] === [] || empty($entry['date'])) {
                    $group['active_index'] = $i;
                    $group['step'] = $entry['services'] === [] ? 'service' : 'individual_date';

                    return;
                }
            }
            $group['active_index'] = count($group['requests']);
        }
        if ($group['active_index'] >= count($group['requests'])) {
            if (($group['collect_beneficiary_names'] ?? false) === true) {
                $group['active_index'] = -1;
                $this->nextIdentity($group);
            } else {
                $this->finish($group);
            }
        } else {
            $group['step'] = 'service';
        }
    }

    private function nextIdentity(array &$group): void
    {
        for ($i = $group['active_index'] + 1; $i < count($group['requests']); $i++) {
            $beneficiary = $group['requests'][$i]['beneficiary'];
            if ($beneficiary['type'] !== 'self' && blank($beneficiary['declared_name'] ?? null)) {
                $group['active_index'] = $i;
                $group['step'] = 'beneficiary_name';
                $group['status'] = 'collecting';

                return;
            }
        }
        $group['active_index'] = count($group['requests']);
        $this->finish($group);
    }

    private function finish(array &$group): void
    {
        if (($group['collect_relationship'] ?? false) === true && ! isset($group['time_relationship'])) {
            $dates = array_unique(array_column($group['requests'], 'date'));
            if (count($dates) > 1) {
                $group['time_relationship'] = 'independent';
            } elseif (count($group['requests']) > 1) {
                $group['step'] = 'relationship';
                $group['status'] = 'collecting';

                return;
            } else {
                $group['time_relationship'] = 'consecutive';
            }
        }
        $group['step'] = 'complete';
        $group['status'] = 'awaiting_human';
    }

    private function summary(array $group): string
    {
        $lines = array_map(fn (array $request) => '• '.($request['beneficiary']['declared_name'] ?? $request['beneficiary']['label']).': '.$this->names($request['services']).' — '.CarbonImmutable::parse($request['date'])->format('d/m/Y'), $group['requests']);

        return "Anotei as preferências:\n\n".implode("\n", $lines)."\n\nVou encaminhar à equipe para validar os beneficiários e consultar os horários. Nenhum agendamento foi confirmado ainda.";
    }

    private function request(int $messageId, int $index, string $type, string $label, array $suggested): array
    {
        return [
            'id' => $messageId.'-'.$index,
            'beneficiary' => ['type' => $type, 'label' => $label, 'declared_name' => null],
            'suggested_services' => $suggested,
            'services' => [],
            'date' => null,
            'status' => 'pending',
        ];
    }

    private function services(string $text, array $catalog): array
    {
        $parts = preg_split('/\s+(?:e|mais)\s+|[+,]/u', $this->normalize($text)) ?: [];
        $selected = [];
        if (count($parts) > 1 && count($parts) <= 5) {
            foreach ($parts as $part) {
                $service = $this->interpreter->service($part, $catalog);
                $item = $service ? $this->catalogItem($service) : null;
                if ($item === null) {
                    // Do not silently discard an unrecognized part of a multi-service answer.
                    return [];
                }
                $selected[(string) $item['id']] = $item;
            }

            return array_values($selected);
        }
        $service = $this->interpreter->service($text, $catalog);
        $item = $service ? $this->catalogItem($service) : null;

        return $item ? [$item] : [];
    }

    private function catalogItem(array $service): ?array
    {
        if (! isset($service['id'], $service['name']) || ! is_scalar($service['id']) || ! is_string($service['name'])) {
            return null;
        }

        return ['id' => $service['id'], 'name' => mb_substr($service['name'], 0, 250)];
    }

    private function names(array $services): string
    {
        return implode(' e ', array_column($services, 'name'));
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', Str::ascii(Str::lower($text))));
    }
}

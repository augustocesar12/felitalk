<?php

namespace App\Services\Scheduling;

use Illuminate\Support\Str;

/** Read-only consultations. Never selects a service or confirms a booking. */
final class GuidedSchedulingConsultation
{
    public function __construct(private readonly GuidedMessageInterpreter $interpreter) {}

    public function supports(array $state, string $text): bool
    {
        $stage = $state['stage'] ?? 'idle';
        if (! in_array($stage, ['service', 'professional', 'date', 'date_alternative', 'slot', 'confirm', 'resume', 'group_intake'], true)
            || ($stage === 'group_intake' && data_get($state, 'group.status') !== 'collecting')
            || ($state['handoff'] ?? false) === true) {
            return false;
        }
        $text = $this->normalize($text);

        return preg_match('/\b(?:qual|quais)\s+(?:os\s+|as\s+)?servicos?\b[^?!.]{0,40}\b(?:tem|existem|disponiveis|oferecem|fazem)\b/u', $text) === 1
            || preg_match('/\b(?:quanto\s+(?:custa|fica|sai|e|vou pagar|tempo\s+(?:leva|demora|dura))|(?:qual|quais)\b[^?!.]{0,60}\b(?:precos?|valor(?:es)?|duracao)|(?:precos?|valor(?:es)?|duracao)\s+(?:d[eoas]|para)|tabela\s+de\s+(?:precos|valores))\b/u', $text) === 1
            || in_array(trim($text, ' ?!.:'), ['preco', 'precos', 'valor', 'valores', 'servicos e valores', 'catalogo', 'servicos', 'duracao'], true);
    }

    public function answer(array $state, string $text, array $catalog): string
    {
        $text = $this->normalize($text);
        $byId = [];
        foreach ($catalog as $service) {
            if (is_array($service) && isset($service['id'], $service['name']) && is_scalar($service['id'])
                && is_string($service['name']) && trim($service['name']) !== '') {
                $byId[(string) $service['id']] = $service;
            }
        }
        if ($byId === []) {
            return 'Não consegui consultar os serviços disponíveis agora. Nenhuma informação do agendamento foi alterada.';
        }

        $matched = array_values(array_filter($byId, fn (array $service): bool => $this->interpreter->service($text, [$service]) !== null));
        $isTotal = preg_match('/\b(?:total|tudo|todos|para os dois|nos dois|para nos dois|para ambos)\b/u', $text) === 1;
        if ($isTotal && $matched === [] && ($state['stage'] ?? null) === 'group_intake') {
            return $this->groupEstimate((array) data_get($state, 'group.requests', []), $byId);
        }
        if ($isTotal && $matched === [] && isset($state['service']['id'])) {
            $item = $byId[(string) $state['service']['id']] ?? null;
            if ($item !== null) {
                return "Serviço selecionado (valor de referência):\n".$this->line($item)."\n\n".$this->disclaimer();
            }
        }

        $items = $matched === [] ? array_values($byId) : $matched;
        $lines = array_map($this->line(...), array_slice($items, 0, 12));
        $title = $matched === [] ? 'Serviços disponíveis (valores de referência):' : 'Valores dos serviços que localizei:';
        if (count($items) > 12) {
            $lines[] = 'Há outros serviços disponíveis. Informe o nome para consultar.';
        }

        return $title."\n\n".implode("\n", $lines)."\n\n".$this->disclaimer();
    }

    private function groupEstimate(array $requests, array $byId): string
    {
        $lines = [];
        $total = 0.0;
        $complete = $requests !== [];
        $hasKnown = false;
        foreach ($requests as $request) {
            $label = (string) ($request['beneficiary']['declared_name'] ?? $request['beneficiary']['label'] ?? 'Beneficiário');
            $services = (array) ($request['services'] ?? []);
            if ($services === []) {
                $lines[] = '• '.$label.': serviços ainda não escolhidos';
                $complete = false;

                continue;
            }
            $subtotal = 0.0;
            $names = [];
            $known = true;
            foreach ($services as $selected) {
                $item = $byId[(string) ($selected['id'] ?? '')] ?? null;
                $price = $item === null ? null : $this->price($item);
                $names[] = $item['name'] ?? $selected['name'] ?? 'Serviço';
                if ($price === null) {
                    $known = false;
                    $complete = false;

                    continue;
                }
                $subtotal += $price;
            }
            if ($known) {
                $total += $subtotal;
                $hasKnown = true;
            }
            $lines[] = '• '.$label.': '.implode(' e ', $names).' — '.($known ? $this->money($subtotal) : 'valor a consultar');
        }
        if ($complete && $hasKnown) {
            $lines[] = 'Total de referência: '.$this->money($total);
        } elseif ($hasKnown) {
            $lines[] = 'Subtotal dos beneficiários com valores conhecidos: '.$this->money($total);
        }
        if (! $complete) {
            $lines[] = 'O total final depende dos serviços e valores pendentes.';
        }

        return "Valores dos serviços já escolhidos:\n\n".implode("\n", $lines)."\n\n".$this->disclaimer();
    }

    private function line(array $item): string
    {
        $price = $this->price($item);
        $duration = filter_var($item['duration_minutes'] ?? null, FILTER_VALIDATE_INT);

        return '• '.$item['name'].' — '.($price === null ? 'valor a consultar' : $this->money($price))
            .($duration !== false && $duration > 0 ? ' · '.$duration.' min' : '');
    }

    private function price(array $item): ?float
    {
        $value = $item['price'] ?? null;

        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0 ? (float) $value : null;
    }

    private function money(float $value): string
    {
        return 'R$ '.number_format($value, 2, ',', '.');
    }

    private function disclaimer(): string
    {
        return 'Valores e durações de referência do catálogo. Podem variar conforme o profissional e a disponibilidade. A consulta não altera nem confirma o agendamento.';
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', Str::ascii(Str::lower($text))));
    }
}

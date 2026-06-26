<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Support\Str;

class MessageVariableService
{
    public const DEFAULT_CUSTOM_VARIABLES = '';

    /**
     * @return array<int, array<string, string>>
     */
    public function catalog(Conversation $conversation, ?User $user = null): array
    {
        $conversation->loadMissing(['contact', 'currentDepartment', 'organization', 'whatsappInstance']);

        $dynamic = [
            [
                'alias' => 'nome',
                'token' => '{{contact_name}}',
                'label' => 'Nome do contato',
                'value' => $conversation->contact?->name ?: 'Cliente',
            ],
            [
                'alias' => 'primeiro_nome',
                'token' => '{{contact_first_name}}',
                'label' => 'Primeiro nome do contato',
                'value' => $this->firstName($conversation->contact?->name),
            ],
            [
                'alias' => 'telefone',
                'token' => '{{contact_phone}}',
                'label' => 'Telefone do contato',
                'value' => $conversation->contact?->phone ?: '',
            ],
            [
                'alias' => 'atendente',
                'token' => '{{attendant_name}}',
                'label' => 'Nome do atendente',
                'value' => trim((string) ($user?->name ?? 'Atendente')),
            ],
            [
                'alias' => 'departamento',
                'token' => '{{department_name}}',
                'label' => 'Departamento atual',
                'value' => $conversation->currentDepartment?->name ?: '',
            ],
            [
                'alias' => 'department',
                'token' => '{{department}}',
                'label' => 'Departamento atual',
                'value' => $conversation->currentDepartment?->name ?: '',
            ],
            [
                'alias' => 'departament',
                'token' => '{{departament}}',
                'label' => 'Departamento atual (compatibilidade)',
                'value' => $conversation->currentDepartment?->name ?: '',
            ],
            [
                'alias' => 'organizacao',
                'token' => '{{organization_name}}',
                'label' => 'Nome da organizacao',
                'value' => $conversation->organization?->name ?: '',
            ],
            [
                'alias' => 'escola',
                'token' => '{{school_name}}',
                'label' => 'Nome da organizacao (legado)',
                'value' => $conversation->organization?->name ?: '',
            ],
            [
                'alias' => 'site',
                'token' => '{{organization_website}}',
                'label' => 'Site da organizacao',
                'value' => (string) (($conversation->organization?->settings ?? [])['website'] ?? ''),
            ],
            [
                'alias' => 'documento_organizacao',
                'token' => '{{organization_document}}',
                'label' => 'Documento da organizacao',
                'value' => $conversation->organization?->document ?: '',
            ],
            [
                'alias' => 'cnpj',
                'token' => '{{school_document}}',
                'label' => 'Documento da organizacao (legado)',
                'value' => $conversation->organization?->document ?: '',
            ],
            [
                'alias' => 'telefone_organizacao',
                'token' => '{{organization_phone}}',
                'label' => 'Telefone da organizacao',
                'value' => $conversation->organization?->phone ?: '',
            ],
            [
                'alias' => 'telefone_escola',
                'token' => '{{school_phone}}',
                'label' => 'Telefone da organizacao (legado)',
                'value' => $conversation->organization?->phone ?: '',
            ],
            [
                'alias' => 'email_organizacao',
                'token' => '{{organization_email}}',
                'label' => 'E-mail da organizacao',
                'value' => $conversation->organization?->email ?: '',
            ],
            [
                'alias' => 'email_escola',
                'token' => '{{school_email}}',
                'label' => 'E-mail da organizacao (legado)',
                'value' => $conversation->organization?->email ?: '',
            ],
        ];

        $custom = collect($this->customVariables($conversation->whatsappInstance, $conversation->currentDepartment))
            ->map(fn (string $value, string $alias) => [
                'alias' => $alias,
                'token' => '{{' . $alias . '}}',
                'label' => 'Variavel personalizada',
                'value' => $value,
            ]);

        return collect($dynamic)
            ->merge($custom)
            ->unique('alias')
            ->values()
            ->all();
    }

    public function render(string $text, Conversation $conversation, ?User $user = null, array $extra = []): string
    {
        $replacements = collect($this->catalog($conversation, $user))
            ->mapWithKeys(function (array $item) {
                $resolvedValue = (string) ($item['value'] ?? '');
                $canonicalToken = (string) ($item['token'] ?? '');
                $canonicalKey = trim($canonicalToken, '{}');

                return array_filter([
                    '{{' . $item['alias'] . '}}' => $resolvedValue,
                    '{' . $item['alias'] . '}' => $resolvedValue,
                    $canonicalToken !== '' ? $canonicalToken : null => $resolvedValue,
                    $canonicalKey !== '' ? '{' . $canonicalKey . '}' : null => $resolvedValue,
                ], fn (string|null $key) => $key !== null, ARRAY_FILTER_USE_KEY);
            })
            ->merge(
                collect($extra)->mapWithKeys(function (mixed $value, string $alias) {
                    $resolvedValue = (string) $value;
                    $normalizedAlias = $this->normalizeAlias($alias);

                    if ($normalizedAlias === '') {
                        return [];
                    }

                    return [
                        '{{' . $normalizedAlias . '}}' => $resolvedValue,
                        '{' . $normalizedAlias . '}' => $resolvedValue,
                    ];
                })
            )
            ->all();

        return strtr($text, $replacements);
    }

    /**
     * @return array<string, string>
     */
    public function customVariables(?WhatsappInstance $instance, ?Department $department = null): array
    {
        return array_merge(
            $this->parseVariables((string) (($instance?->settings ?? [])['custom_message_variables'] ?? '')),
            $this->parseVariables((string) ($department?->custom_message_variables ?? ''))
        );
    }

    /**
     * @return array<string, string>
     */
    private function parseVariables(string $raw): array
    {
        $raw = trim($raw);

        if ($raw === '') {
            return [];
        }

        $variables = [];
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $totalLines = count($lines);

        for ($index = 0; $index < $totalLines; $index++) {
            $line = $lines[$index];
            $line = trim($line);

            if ($line === '' || Str::startsWith($line, '#')) {
                continue;
            }

            [$alias, $value] = array_pad(preg_split('/\s*(?:=>|=|:)\s*/', $line, 2) ?: [], 2, null);

            $alias = $this->normalizeAlias((string) $alias);
            $value = trim((string) $value);

            if ($alias === '' || $value === '') {
                continue;
            }

            [$value, $index] = $this->resolveVariableValue($value, $lines, $index);

            if ($value === '') {
                continue;
            }

            $variables[$alias] = $value;
        }

        return $variables;
    }

    /**
     * @param array<int, string> $lines
     * @return array{0: string, 1: int}
     */
    private function resolveVariableValue(string $value, array $lines, int $currentIndex): array
    {
        foreach (['"""', "'''"] as $delimiter) {
            if (! Str::startsWith($value, $delimiter)) {
                continue;
            }

            $withoutOpening = substr($value, strlen($delimiter));
            $closingPosition = strpos($withoutOpening, $delimiter);

            if ($closingPosition !== false) {
                $inlineValue = substr($withoutOpening, 0, $closingPosition);

                return [$this->decodeEscapedValue(trim($inlineValue)), $currentIndex];
            }

            $buffer = [$withoutOpening];
            $lineCount = count($lines);

            for ($index = $currentIndex + 1; $index < $lineCount; $index++) {
                $candidate = $lines[$index];
                $closingPosition = strpos($candidate, $delimiter);

                if ($closingPosition === false) {
                    $buffer[] = $candidate;
                    continue;
                }

                $buffer[] = substr($candidate, 0, $closingPosition);

                return [$this->decodeEscapedValue(trim(implode("\n", $buffer))), $index];
            }

            return [$this->decodeEscapedValue(trim(implode("\n", $buffer))), $lineCount - 1];
        }

        return [$this->decodeEscapedValue($value), $currentIndex];
    }

    private function decodeEscapedValue(string $value): string
    {
        return str_replace(
            ['\\r\\n', '\\n', '\\r', '\\t'],
            ["\n", "\n", "\n", "\t"],
            $value
        );
    }

    private function normalizeAlias(string $alias): string
    {
        $normalized = Str::of($alias)
            ->replace(['{{', '}}', '{', '}', '@'], '')
            ->ascii()
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', '_')
            ->trim('_')
            ->toString();

        return $normalized;
    }

    private function firstName(?string $name): string
    {
        $name = trim((string) $name);

        if ($name === '') {
            return 'Cliente';
        }

        return Str::of($name)->before(' ')->toString();
    }
}

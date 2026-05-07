<?php

namespace Database\Seeders;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SchoolSupportDemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(SchoolSupportBaseSeeder::class);
        $this->call(SchoolSupportUserSeeder::class);

        $organization = Organization::query()->firstOrCreate(
            ['name' => 'Portal Escolar'],
            [
                'timezone' => 'America/Sao_Paulo',
                'is_active' => true,
            ]
        );

        $departments = collect(['Secretaria', 'Coordenacao', 'Financeiro', 'Direcao'])
            ->mapWithKeys(function (string $name, int $index) use ($organization) {
                $department = Department::query()->updateOrCreate(
                    [
                        'organization_id' => $organization->id,
                        'slug' => Str::slug($name),
                    ],
                    [
                        'name' => $name,
                        'is_default' => $name === 'Secretaria',
                        'is_active' => true,
                        'sort_order' => $index + 1,
                    ]
                );

                return [$name => $department];
            });

        $attendants = collect([
            ['name' => 'Atendente Secretaria', 'email' => 'secretaria.demo@portal.test', 'department' => 'Secretaria', 'pivot_role' => 'attendant'],
            ['name' => 'Coordenador Demo', 'email' => 'coordenacao.demo@portal.test', 'department' => 'Coordenacao', 'pivot_role' => 'responsible'],
            ['name' => 'Financeiro Demo', 'email' => 'financeiro.demo@portal.test', 'department' => 'Financeiro', 'pivot_role' => 'attendant'],
            ['name' => 'Direcao Demo', 'email' => 'direcao.demo@portal.test', 'department' => 'Direcao', 'pivot_role' => 'manager'],
        ])->mapWithKeys(function (array $data) use ($organization, $departments) {
            $user = User::query()->firstOrCreate(
                ['email' => $data['email']],
                [
                    'organization_id' => $organization->id,
                    'name' => $data['name'],
                    'password' => Hash::make('password'),
                    'role' => User::ROLE_ATTENDANT,
                ]
            );

            $departments[$data['department']]->users()->syncWithoutDetaching([
                $user->id => [
                    'organization_id' => $organization->id,
                    'role' => $data['pivot_role'],
                    'is_active' => true,
                ],
            ]);

            return [$data['department'] => $user];
        });

        $instance = WhatsappInstance::query()->firstOrCreate(
            [
                'organization_id' => $organization->id,
                'instance_key' => 'portal-escolar-demo',
            ],
            [
                'name' => 'WhatsApp Escola Demo',
                'provider' => 'evolution_go',
                'base_url' => 'https://evolution.example.test',
                'api_key' => 'demo-key',
                'phone_number' => '5511999990000',
                'status' => 'connected',
                'is_active' => true,
            ]
        );

        $records = [
            [
                'name' => 'Maria Silva',
                'phone' => '5511999991111',
                'contact_type' => 'parent',
                'student_name' => 'Lucas Silva',
                'relationship' => 'mother',
                'department' => 'Secretaria',
                'status' => 'waiting',
                'priority' => 'normal',
                'assigned_department' => null,
                'last_message' => 'Bom dia, preciso justificar a falta do Lucas.',
                'unread_count' => 2,
                'messages' => [
                    ['inbound', 'Bom dia, preciso justificar a falta do Lucas.'],
                    ['inbound', 'Ele teve consulta medica hoje cedo.'],
                ],
            ],
            [
                'name' => 'Joao Pereira',
                'phone' => '5511988882222',
                'contact_type' => 'prospect',
                'student_name' => null,
                'relationship' => null,
                'department' => 'Coordenacao',
                'status' => 'open',
                'priority' => 'high',
                'assigned_department' => 'Coordenacao',
                'last_message' => 'Gostaria de saber sobre transferencia para o ensino medio.',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Gostaria de saber sobre transferencia para o ensino medio.'],
                    ['outbound', 'Ola, vamos verificar as vagas disponiveis.'],
                ],
            ],
            [
                'name' => 'Ana Costa',
                'phone' => '5511977773333',
                'contact_type' => 'parent',
                'student_name' => 'Beatriz Costa',
                'relationship' => 'guardian',
                'department' => 'Financeiro',
                'status' => 'closed',
                'priority' => 'normal',
                'assigned_department' => 'Financeiro',
                'last_message' => 'Obrigada pelo envio da segunda via.',
                'unread_count' => 0,
                'messages' => [
                    ['inbound', 'Preciso da segunda via do boleto.'],
                    ['outbound', 'Segue o link para pagamento.'],
                    ['inbound', 'Obrigada pelo envio da segunda via.'],
                ],
            ],
            [
                'name' => 'Carlos Mendes',
                'phone' => '5511966664444',
                'contact_type' => 'supplier',
                'student_name' => null,
                'relationship' => null,
                'department' => 'Direcao',
                'status' => 'waiting',
                'priority' => 'urgent',
                'assigned_department' => null,
                'last_message' => 'Preciso falar com a direcao sobre uma reuniao.',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Preciso falar com a direcao sobre uma reuniao.'],
                ],
            ],
            [
                'name' => 'Fernanda Lima',
                'phone' => '5511955555555',
                'contact_type' => 'student',
                'student_name' => 'Fernanda Lima',
                'relationship' => 'student',
                'department' => 'Secretaria',
                'status' => 'open',
                'priority' => 'normal',
                'assigned_department' => 'Secretaria',
                'last_message' => 'Pode retirar a declaracao amanha a partir das 10h.',
                'unread_count' => 0,
                'messages' => [
                    ['inbound', 'Ola, preciso de uma declaracao de matricula.'],
                    ['outbound', 'Pode retirar a declaracao amanha a partir das 10h.'],
                ],
            ],
            [
                'name' => 'Roberta Almeida',
                'phone' => '5511944446666',
                'contact_type' => 'parent',
                'student_name' => 'Pedro Almeida',
                'relationship' => 'mother',
                'department' => 'Coordenacao',
                'status' => 'waiting',
                'priority' => 'high',
                'assigned_department' => null,
                'last_message' => 'Preciso conversar sobre uma ocorrencia em sala.',
                'unread_count' => 3,
                'messages' => [
                    ['inbound', 'Boa tarde, sou mae do Pedro.'],
                    ['inbound', 'Preciso conversar sobre uma ocorrencia em sala.'],
                    ['inbound', 'Podem me retornar ainda hoje?'],
                ],
            ],
            [
                'name' => 'Marcos Oliveira',
                'phone' => '5511933337777',
                'contact_type' => 'employee',
                'student_name' => null,
                'relationship' => null,
                'department' => 'Direcao',
                'status' => 'open',
                'priority' => 'normal',
                'assigned_department' => 'Direcao',
                'last_message' => 'Vou separar os documentos e envio ate o fim do dia.',
                'unread_count' => 0,
                'messages' => [
                    ['inbound', 'Bom dia, preciso validar a pauta da reuniao pedagogica.'],
                    ['outbound', 'Vou separar os documentos e envio ate o fim do dia.'],
                ],
            ],
            [
                'name' => 'Camila Rocha',
                'phone' => '5511922228888',
                'contact_type' => 'prospect',
                'student_name' => 'Livia Rocha',
                'relationship' => 'guardian',
                'department' => 'Secretaria',
                'status' => 'waiting',
                'priority' => 'normal',
                'assigned_department' => null,
                'last_message' => 'Quais documentos preciso para matricula?',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Ola, tenho interesse em matricular minha filha.'],
                    ['inbound', 'Quais documentos preciso para matricula?'],
                ],
            ],
            [
                'name' => 'Paulo Santos',
                'phone' => '5511911119999',
                'contact_type' => 'parent',
                'student_name' => 'Rafael Santos',
                'relationship' => 'father',
                'department' => 'Financeiro',
                'status' => 'open',
                'priority' => 'urgent',
                'assigned_department' => 'Financeiro',
                'last_message' => 'Estamos verificando o abatimento informado.',
                'unread_count' => 2,
                'messages' => [
                    ['inbound', 'Meu boleto veio com valor diferente.'],
                    ['outbound', 'Estamos verificando o abatimento informado.'],
                    ['inbound', 'Preciso resolver antes do vencimento.'],
                ],
            ],
            [
                'name' => 'Juliana Martins',
                'phone' => '5511900001212',
                'contact_type' => 'community',
                'student_name' => null,
                'relationship' => null,
                'department' => 'Secretaria',
                'status' => 'closed',
                'priority' => 'low',
                'assigned_department' => 'Secretaria',
                'last_message' => 'Obrigada pelas informacoes.',
                'unread_count' => 0,
                'messages' => [
                    ['inbound', 'Gostaria de saber o horario de atendimento da escola.'],
                    ['outbound', 'Atendemos de segunda a sexta, das 8h as 18h.'],
                    ['inbound', 'Obrigada pelas informacoes.'],
                ],
            ],
            [
                'name' => 'Fornecedor Uniformes Alfa',
                'phone' => '5511900003434',
                'contact_type' => 'supplier',
                'student_name' => null,
                'relationship' => null,
                'department' => 'Direcao',
                'status' => 'closed',
                'priority' => 'normal',
                'assigned_department' => 'Direcao',
                'last_message' => 'Reuniao agendada para quinta-feira.',
                'unread_count' => 0,
                'messages' => [
                    ['inbound', 'Podemos apresentar a nova tabela de uniformes?'],
                    ['outbound', 'Reuniao agendada para quinta-feira.'],
                ],
            ],
            [
                'name' => 'Thiago Nunes',
                'phone' => '5511900005656',
                'contact_type' => 'student',
                'student_name' => 'Thiago Nunes',
                'relationship' => 'student',
                'department' => 'Coordenacao',
                'status' => 'open',
                'priority' => 'normal',
                'assigned_department' => 'Coordenacao',
                'last_message' => 'A coordenacao vai te chamar no intervalo.',
                'unread_count' => 0,
                'messages' => [
                    ['inbound', 'Preciso falar sobre troca de turma.'],
                    ['outbound', 'A coordenacao vai te chamar no intervalo.'],
                ],
            ],
            [
                'name' => 'Silvia Fernandes',
                'phone' => '5511900007878',
                'contact_type' => 'parent',
                'student_name' => 'Helena Fernandes',
                'relationship' => 'guardian',
                'department' => 'Financeiro',
                'status' => 'waiting',
                'priority' => 'normal',
                'assigned_department' => null,
                'last_message' => 'Consigo parcelar a mensalidade deste mes?',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Consigo parcelar a mensalidade deste mes?'],
                ],
            ],
            [
                'name' => 'Renata Souza',
                'phone' => '5511891110001',
                'contact_type' => 'parent',
                'student_name' => 'Gabriel Souza',
                'relationship' => 'mother',
                'department' => 'Secretaria',
                'status' => 'waiting',
                'priority' => 'normal',
                'assigned_department' => null,
                'last_message' => 'Preciso atualizar meu telefone no cadastro.',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Preciso atualizar meu telefone no cadastro.'],
                ],
            ],
            [
                'name' => 'Eduardo Barros',
                'phone' => '5511891110002',
                'contact_type' => 'parent',
                'student_name' => 'Clara Barros',
                'relationship' => 'father',
                'department' => 'Financeiro',
                'status' => 'waiting',
                'priority' => 'high',
                'assigned_department' => null,
                'last_message' => 'Meu pagamento ainda consta em aberto.',
                'unread_count' => 2,
                'messages' => [
                    ['inbound', 'Paguei ontem pelo banco.'],
                    ['inbound', 'Meu pagamento ainda consta em aberto.'],
                ],
            ],
            [
                'name' => 'Patricia Gomes',
                'phone' => '5511891110003',
                'contact_type' => 'prospect',
                'student_name' => 'Vitor Gomes',
                'relationship' => 'guardian',
                'department' => 'Secretaria',
                'status' => 'waiting',
                'priority' => 'normal',
                'assigned_department' => null,
                'last_message' => 'Ainda ha vaga para o periodo da tarde?',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Ainda ha vaga para o periodo da tarde?'],
                ],
            ],
            [
                'name' => 'Leandro Reis',
                'phone' => '5511891110004',
                'contact_type' => 'student',
                'student_name' => 'Leandro Reis',
                'relationship' => 'student',
                'department' => 'Coordenacao',
                'status' => 'waiting',
                'priority' => 'normal',
                'assigned_department' => null,
                'last_message' => 'Quero pedir segunda chamada da prova.',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Quero pedir segunda chamada da prova.'],
                ],
            ],
            [
                'name' => 'Marta Azevedo',
                'phone' => '5511891110005',
                'contact_type' => 'parent',
                'student_name' => 'Sofia Azevedo',
                'relationship' => 'mother',
                'department' => 'Coordenacao',
                'status' => 'waiting',
                'priority' => 'urgent',
                'assigned_department' => null,
                'last_message' => 'Minha filha relatou bullying no intervalo.',
                'unread_count' => 3,
                'messages' => [
                    ['inbound', 'Preciso falar com a coordenacao.'],
                    ['inbound', 'Minha filha relatou bullying no intervalo.'],
                    ['inbound', 'Podem me chamar com urgencia?'],
                ],
            ],
            [
                'name' => 'Andre Tavares',
                'phone' => '5511891110006',
                'contact_type' => 'supplier',
                'student_name' => null,
                'relationship' => null,
                'department' => 'Direcao',
                'status' => 'waiting',
                'priority' => 'low',
                'assigned_department' => null,
                'last_message' => 'Gostaria de apresentar proposta de material grafico.',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Gostaria de apresentar proposta de material grafico.'],
                ],
            ],
            [
                'name' => 'Bianca Ferreira',
                'phone' => '5511891110007',
                'contact_type' => 'employee',
                'student_name' => null,
                'relationship' => null,
                'department' => 'Direcao',
                'status' => 'waiting',
                'priority' => 'normal',
                'assigned_department' => null,
                'last_message' => 'Preciso confirmar minha escala da proxima semana.',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Preciso confirmar minha escala da proxima semana.'],
                ],
            ],
            [
                'name' => 'Helena Prado',
                'phone' => '5511891110008',
                'contact_type' => 'community',
                'student_name' => null,
                'relationship' => null,
                'department' => 'Secretaria',
                'status' => 'waiting',
                'priority' => 'normal',
                'assigned_department' => null,
                'last_message' => 'A escola tera evento aberto este mes?',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'A escola tera evento aberto este mes?'],
                ],
            ],
            [
                'name' => 'Rafael Campos',
                'phone' => '5511891110009',
                'contact_type' => 'parent',
                'student_name' => 'Daniel Campos',
                'relationship' => 'father',
                'department' => 'Financeiro',
                'status' => 'waiting',
                'priority' => 'normal',
                'assigned_department' => null,
                'last_message' => 'Podem enviar informe para imposto de renda?',
                'unread_count' => 1,
                'messages' => [
                    ['inbound', 'Podem enviar informe para imposto de renda?'],
                ],
            ],
            [
                'name' => 'Tais Ribeiro',
                'phone' => '5511891110010',
                'contact_type' => 'prospect',
                'student_name' => 'Marina Ribeiro',
                'relationship' => 'guardian',
                'department' => 'Secretaria',
                'status' => 'waiting',
                'priority' => 'high',
                'assigned_department' => null,
                'last_message' => 'Quero agendar visita para conhecer a escola.',
                'unread_count' => 2,
                'messages' => [
                    ['inbound', 'Boa tarde!'],
                    ['inbound', 'Quero agendar visita para conhecer a escola.'],
                ],
            ],
        ];

        foreach ($records as $record) {
            $contact = Contact::query()->updateOrCreate(
                [
                    'organization_id' => $organization->id,
                    'phone' => $record['phone'],
                ],
                [
                    'name' => $record['name'],
                    'contact_type' => $record['contact_type'],
                    'student_name' => $record['student_name'],
                    'relationship' => $record['relationship'],
                ]
            );

            $conversation = Conversation::query()->updateOrCreate(
                [
                    'organization_id' => $organization->id,
                    'contact_id' => $contact->id,
                    'origin' => 'manual',
                    'subject' => 'Atendimento demo',
                ],
                [
                    'whatsapp_instance_id' => $instance->id,
                    'current_department_id' => $departments[$record['department']]->id,
                    'assigned_user_id' => $record['assigned_department'] ? $attendants[$record['assigned_department']]->id : null,
                    'assigned_at' => $record['assigned_department'] ? now()->subMinutes(90) : null,
                    'status' => $record['status'],
                    'priority' => $record['priority'],
                    'last_message' => $record['last_message'],
                    'last_message_at' => now()->subMinutes(random_int(10, 180)),
                    'unread_count' => $record['unread_count'],
                    'closed_at' => $record['status'] === 'closed' ? now()->subMinutes(30) : null,
                ]
            );

            foreach ($record['messages'] as $index => [$direction, $body]) {
                ConversationMessage::query()->updateOrCreate(
                    [
                        'organization_id' => $organization->id,
                        'conversation_id' => $conversation->id,
                        'external_message_id' => 'demo-' . $conversation->id . '-' . ($index + 1),
                    ],
                    [
                        'whatsapp_instance_id' => $instance->id,
                        'direction' => $direction,
                        'sender_type' => $direction === 'inbound' ? 'contact' : 'attendant',
                        'sender_user_id' => $direction === 'outbound' && $record['assigned_department']
                            ? $attendants[$record['assigned_department']]->id
                            : null,
                        'contact_phone' => $contact->phone,
                        'message_type' => 'text',
                        'body' => $body,
                        'status' => $direction === 'inbound' ? 'received' : 'sent_simulated',
                        'received_at' => $direction === 'inbound' ? now()->subMinutes(120 - ($index * 10)) : null,
                        'sent_at' => $direction === 'outbound' ? now()->subMinutes(120 - ($index * 10)) : null,
                    ]
                );
            }
        }
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Department extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'parent_department_id',
        'name',
        'slug',
        'description',
        'initial_message',
        'notification_email',
        'hierarchy_name',
        'color',
        'is_default',
        'is_active',
        'is_public_entry',
        'is_internal_entry',
        'is_ticket_department',
        'show_attendant_name_on_messages',
        'payment_enabled',
        'event_table_sales_enabled',
        'payment_provider',
        'payment_settings',
        'payment_credentials',
        'custom_message_variables',
        'sla_department_first_response_minutes',
        'sla_attendant_first_response_minutes',
        'sla_notify_responsible_after_minutes',
        'sla_notify_attendant_after_minutes',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'is_public_entry' => 'boolean',
            'is_internal_entry' => 'boolean',
            'is_ticket_department' => 'boolean',
            'show_attendant_name_on_messages' => 'boolean',
            'payment_enabled' => 'boolean',
            'event_table_sales_enabled' => 'boolean',
            'payment_settings' => 'array',
            'payment_credentials' => 'encrypted:array',
            'sla_department_first_response_minutes' => 'integer',
            'sla_attendant_first_response_minutes' => 'integer',
            'sla_notify_responsible_after_minutes' => 'integer',
            'sla_notify_attendant_after_minutes' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function parentDepartment(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_department_id');
    }

    public function childDepartments(): HasMany
    {
        return $this->hasMany(self::class, 'parent_department_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot(['organization_id', 'role', 'job_title', 'hierarchy_level', 'can_view_descendant_histories', 'is_active'])
            ->withTimestamps();
    }

    public function activeUsers(): BelongsToMany
    {
        return $this->users()->wherePivot('is_active', true);
    }

    public function businessHours(): HasMany
    {
        return $this->hasMany(DepartmentBusinessHour::class)
            ->orderBy('day_of_week')
            ->orderBy('interval_order');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'current_department_id');
    }

    public function quickReplies(): HasMany
    {
        return $this->hasMany(QuickReply::class);
    }

    public function messageTemplates(): HasMany
    {
        return $this->hasMany(MessageTemplate::class);
    }

    public function suggestedConversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'ai_suggested_department_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ConversationPayment::class);
    }

    public function paymentProducts(): HasMany
    {
        return $this->hasMany(DepartmentPaymentProduct::class)
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    public function events(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_department')->withTimestamps();
    }

    public function eventCarts(): HasMany
    {
        return $this->hasMany(EventCart::class);
    }

    public function paymentProviderIsValidated(): bool
    {
        $settings = $this->payment_settings ?? [];

        return (bool) $this->payment_enabled
            && filled($this->payment_provider)
            && ($settings['last_test_status'] ?? null) === 'success'
            && filled($settings['validated_at'] ?? null);
    }

    public function paymentEnabledAt(): ?Carbon
    {
        $value = $this->payment_settings['enabled_at'] ?? null;

        if (! filled($value)) {
            return null;
        }

        return Carbon::parse((string) $value);
    }

    public function paymentInitialMessage(): ?string
    {
        $message = trim((string) ($this->payment_settings['initial_message'] ?? ''));

        return $message !== '' ? $message : null;
    }

    public function paymentMethodEnabled(string $method): bool
    {
        if (! $this->payment_enabled || blank($this->payment_provider)) {
            return false;
        }

        $settings = $this->payment_settings ?? [];
        $normalizedMethod = strtolower(trim($method));

        return match ($normalizedMethod) {
            'pix' => (bool) ($settings['pix_enabled'] ?? true),
            'credit_card', 'card' => (bool) ($settings['credit_card_enabled'] ?? false),
            'boleto' => (bool) ($settings['boleto_enabled'] ?? false),
            default => false,
        };
    }

    public function hasAnyPaymentMethodEnabled(): bool
    {
        return collect(['pix', 'credit_card', 'boleto'])->contains(fn (string $method) => $this->paymentMethodEnabled($method));
    }

    public function paymentEnvironment(): string
    {
        $environment = strtolower(trim((string) (($this->payment_settings ?? [])['environment'] ?? 'production')));

        return in_array($environment, ['sandbox', 'production'], true)
            ? $environment
            : 'production';
    }

    public function initialMessage(): ?string
    {
        $message = trim((string) ($this->initial_message ?? ''));

        return $message !== '' ? $message : null;
    }

    public function paymentFlowAvailableForConversation(?Conversation $conversation): bool
    {
        if (! $conversation) {
            return false;
        }

        $enabledAt = $this->paymentEnabledAt();

        if (! $enabledAt) {
            return true;
        }

        return $conversation->created_at !== null
            && $conversation->created_at->greaterThanOrEqualTo($enabledAt);
    }
}

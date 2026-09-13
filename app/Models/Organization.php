<?php

namespace App\Models;

use App\Services\Billing\PlanFeatureService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Organization extends Model
{
    use HasFactory;

    public const PLAN_ESSENTIAL = 'essential';

    public const PLAN_PRO = 'pro';

    protected $fillable = [
        'name',
        'legal_name',
        'document',
        'email',
        'phone',
        'timezone',
        'plan',
        'enabled_addons',
        'settings',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'enabled_addons' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function whatsappInstances(): HasMany
    {
        return $this->hasMany(WhatsappInstance::class);
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function crmOpportunities(): HasMany
    {
        return $this->hasMany(CrmOpportunity::class);
    }

    public function conversationMessages(): HasMany
    {
        return $this->hasMany(ConversationMessage::class);
    }

    public function conversationEvents(): HasMany
    {
        return $this->hasMany(ConversationEvent::class);
    }

    public function conversationAttachments(): HasMany
    {
        return $this->hasMany(ConversationAttachment::class);
    }

    public function quickReplies(): HasMany
    {
        return $this->hasMany(QuickReply::class);
    }

    public function automationWebhooks(): HasMany
    {
        return $this->hasMany(AutomationWebhook::class);
    }

    public function license(): HasOne
    {
        return $this->hasOne(OrganizationLicense::class);
    }

    public function apiUsageLogs(): HasMany
    {
        return $this->hasMany(ApiUsageLog::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(OrganizationDomain::class);
    }

    public function tutorialsEnabled(): bool
    {
        return (bool) (($this->settings ?? [])['tutorials_enabled'] ?? true);
    }

    public function hasFeature(string $feature): bool
    {
        return app(PlanFeatureService::class)->organizationHasFeature($this, $feature);
    }

    public function planLabel(): string
    {
        return (string) config("product.plans.{$this->plan}.label", ucfirst((string) $this->plan));
    }

    /**
     * @return array<string, string>
     */
    public function enabledFeatureLabels(): array
    {
        return app(PlanFeatureService::class)->enabledFeatureLabels($this);
    }
}

<?php

namespace App\Models;

use App\Services\Billing\PlanFeatureService;
use App\Services\Features\FeatureManager;
use App\Services\Storage\AttachmentDeletionService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Organization extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::deleting(fn (self $organization) => app(AttachmentDeletionService::class)
            ->stageOrganization($organization));
        static::deleted(fn (self $organization) => app(AttachmentDeletionService::class)
            ->dispatchPendingForOrganization((int) $organization->id));
    }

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
        'licensing_external_id',
        'licensing_status',
        'provisioning_status',
        'erpro_customer_external_id',
        'erpro_license_id',
        'provisioning_event_id',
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

    public function customerCompanies(): HasMany
    {
        return $this->hasMany(CustomerCompany::class);
    }

    public function contactIdentities(): HasMany
    {
        return $this->hasMany(ContactIdentity::class);
    }

    public function externalReferences(): HasMany
    {
        return $this->hasMany(ExternalReference::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function crmOpportunities(): HasMany
    {
        return $this->hasMany(CrmOpportunity::class);
    }

    public function pipelines(): HasMany
    {
        return $this->hasMany(Pipeline::class);
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }

    public function automationRules(): HasMany
    {
        return $this->hasMany(AutomationRule::class);
    }

    public function conversationContexts(): HasMany
    {
        return $this->hasMany(ConversationContext::class);
    }

    public function conversationTopics(): HasMany
    {
        return $this->hasMany(ConversationTopic::class);
    }

    public function conversationAssignments(): HasMany
    {
        return $this->hasMany(ConversationAssignment::class);
    }

    public function slaPolicies(): HasMany
    {
        return $this->hasMany(SlaPolicy::class);
    }

    public function auditTrails(): HasMany
    {
        return $this->hasMany(AuditTrail::class);
    }

    public function videoRooms(): HasMany
    {
        return $this->hasMany(VideoRoom::class);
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

    public function storageUsage(): HasOne
    {
        return $this->hasOne(OrganizationStorageUsage::class);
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

    public function onboarding(): HasOne
    {
        return $this->hasOne(OrganizationOnboarding::class);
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
        $catalog = config('features.catalog', []);

        if (array_key_exists($feature, $catalog)) {
            return app(FeatureManager::class)->enabled($this, $feature);
        }

        return app(PlanFeatureService::class)->organizationHasFeature($this, $feature);
    }

    public function usesLegacyLocalLicensing(): bool
    {
        return in_array($this->licensing_status ?: 'legacy_local', ['legacy', 'legacy_local'], true);
    }

    public function isCommerciallyAuthorized(): bool
    {
        return $this->usesLegacyLocalLicensing() || $this->licensing_status === 'licensed';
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

<?php

namespace App\Providers;

use App\Models\AiRun;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Course;
use App\Models\CourseInstitution;
use App\Models\EligibilityRule;
use App\Models\Institution;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeFee;
use App\Models\KnowledgeItem;
use App\Models\Lead;
use App\Models\LeadTask;
use App\Models\Location;
use App\Models\Payment;
use App\Models\PaymentOrder;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantAiConfig;
use App\Models\TenantDomain;
use App\Models\TenantMembership;
use App\Models\TenantMessagingIntegration;
use App\Models\TenantNote;
use App\Models\TenantSite;
use App\Models\User;
use App\Models\WidgetKey;
use App\Policies\AiRunPolicy;
use App\Policies\AuditLogPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\CourseInstitutionPolicy;
use App\Policies\CoursePolicy;
use App\Policies\EligibilityRulePolicy;
use App\Policies\InstitutionPolicy;
use App\Policies\KnowledgeDocumentPolicy;
use App\Policies\KnowledgeFeePolicy;
use App\Policies\KnowledgeItemPolicy;
use App\Policies\LeadPolicy;
use App\Policies\LeadTaskPolicy;
use App\Policies\LocationPolicy;
use App\Policies\PaymentOrderPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PlanPolicy;
use App\Policies\ServicePolicy;
use App\Policies\SubscriptionPolicy;
use App\Policies\TenantAiConfigPolicy;
use App\Policies\TenantConfigurationPolicy;
use App\Policies\TenantDomainPolicy;
use App\Policies\TenantKnowledgePolicy;
use App\Policies\TenantMembershipPolicy;
use App\Policies\TenantMessagingIntegrationPolicy;
use App\Policies\TenantNotePolicy;
use App\Policies\TenantPolicy;
use App\Policies\TenantSitePolicy;
use App\Policies\TenantWidgetSettingsPolicy;
use App\Policies\UserPolicy;
use App\Policies\WidgetKeyPolicy;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    protected $policies = [
        Tenant::class => TenantPolicy::class,
        TenantAiConfig::class => TenantAiConfigPolicy::class,
        TenantMembership::class => TenantMembershipPolicy::class,
        TenantNote::class => TenantNotePolicy::class,
        WidgetKey::class => WidgetKeyPolicy::class,
        TenantDomain::class => TenantDomainPolicy::class,
        TenantSite::class => TenantSitePolicy::class,
        Conversation::class => ConversationPolicy::class,
        Service::class => ServicePolicy::class,
        Course::class => CoursePolicy::class,
        Institution::class => InstitutionPolicy::class,
        Location::class => LocationPolicy::class,
        KnowledgeItem::class => KnowledgeItemPolicy::class,
        KnowledgeFee::class => KnowledgeFeePolicy::class,
        EligibilityRule::class => EligibilityRulePolicy::class,
        KnowledgeDocument::class => KnowledgeDocumentPolicy::class,
        CourseInstitution::class => CourseInstitutionPolicy::class,
        AiRun::class => AiRunPolicy::class,
        AuditLog::class => AuditLogPolicy::class,
        Lead::class => LeadPolicy::class,
        LeadTask::class => LeadTaskPolicy::class,
        Plan::class => PlanPolicy::class,
        PaymentOrder::class => PaymentOrderPolicy::class,
        Payment::class => PaymentPolicy::class,
        TenantMessagingIntegration::class => TenantMessagingIntegrationPolicy::class,
        Subscription::class => SubscriptionPolicy::class,
        User::class => UserPolicy::class,
    ];

    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
    }

    public function boot(): void
    {
        foreach ($this->policies as $model => $policy) {
            Gate::policy($model, $policy);
        }

        Gate::define('manageWidgetSettings', [TenantWidgetSettingsPolicy::class, 'update']);
        Gate::define('viewWidgetSettings', [TenantWidgetSettingsPolicy::class, 'view']);
        Gate::define('viewTenantConfiguration', [TenantConfigurationPolicy::class, 'viewAny']);
        Gate::define('manageTenantConfiguration', [TenantConfigurationPolicy::class, 'manage']);
        Gate::define('viewTenantKnowledge', [TenantKnowledgePolicy::class, 'viewAny']);
        Gate::define('manageTenantKnowledge', [TenantKnowledgePolicy::class, 'manage']);
        Gate::define('viewKnowledgeDiagnostics', [TenantKnowledgePolicy::class, 'viewDiagnostics']);
        Gate::define('exportTenantKnowledge', [TenantKnowledgePolicy::class, 'exportKnowledge']);
        Gate::define('manageKnowledgeAliases', [TenantKnowledgePolicy::class, 'manageAliases']);
        Gate::define('manageCounsellorSettings', [TenantKnowledgePolicy::class, 'manageCounsellorSettings']);
        Gate::define('reviewUnansweredQuestions', [TenantKnowledgePolicy::class, 'reviewUnansweredQuestions']);
        Gate::define('createDraftFromQuestion', [TenantKnowledgePolicy::class, 'createDraftFromQuestion']);
        Gate::define('viewTenantAiConfiguration', [TenantAiConfigPolicy::class, 'viewAny']);
        Gate::define('manageTenantLeads', fn (User $user, Tenant $tenant) => app(LeadPolicy::class)->viewAny($user, $tenant));
        Gate::define('workCounsellorLeads', fn (User $user, Tenant $tenant) => $user->tenantRoleFor($tenant)?->canWorkAssignedLeads() ?? false);
    }
}

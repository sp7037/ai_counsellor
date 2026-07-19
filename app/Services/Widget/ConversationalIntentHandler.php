<?php

namespace App\Services\Widget;

use App\Models\Tenant;
use App\Models\TenantSite;
use App\Services\Configuration\TenantConfigurationResolver;

class ConversationalIntentHandler
{
    public function __construct(
        private readonly TenantConfigurationResolver $configuration,
    ) {}

    /**
     * @return array{intent: string, reply: string, sender_name: ?string}|null
     */
    public function respond(Tenant $tenant, ?TenantSite $site, string $message): ?array
    {
        $intent = $this->classify($message);

        if ($intent === null) {
            return null;
        }

        if ($site?->tenant_id !== $tenant->id) {
            $site = null;
        }

        $settings = $this->configuration->settings($tenant);
        $assistantName = trim((string) ($settings->assistant_name ?? ''));
        $organizationName = trim((string) ($site?->name ?: $settings->display_name ?: $tenant->name));

        return [
            'intent' => $intent,
            'reply' => $this->reply($intent, $assistantName, $organizationName),
            'sender_name' => $assistantName !== '' ? $assistantName : null,
        ];
    }

    private function classify(string $message): ?string
    {
        $normalized = mb_strtolower(trim($message));
        $normalized = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $normalized) ?? $normalized;
        $normalized = trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized);

        if ($normalized === '') {
            return null;
        }

        if (preg_match('/^(?:hi|hello|hey)(?: there)?$/u', $normalized)) {
            return 'greeting';
        }

        if (in_array($normalized, [
            'good morning',
            'good afternoon',
            'good evening',
            'namaste',
            'salaam',
            'assalamualaikum',
            'assalamu alaikum',
        ], true)) {
            return 'greeting';
        }

        if (in_array($normalized, [
            'thanks',
            'thank you',
            'thanks so much',
            'thank you so much',
            'okay',
            'ok',
            'got it',
        ], true)) {
            return 'acknowledgement';
        }

        if (in_array($normalized, [
            'bye',
            'goodbye',
            'see you',
            'good night',
        ], true)) {
            return 'closing';
        }

        if ($normalized === 'who are you') {
            return 'identity';
        }

        if (in_array($normalized, ['what can you help me with', 'help'], true)) {
            return 'help';
        }

        return null;
    }

    private function reply(string $intent, string $assistantName, string $organizationName): string
    {
        $greetingIdentity = $assistantName !== ''
            ? $assistantName.', your counsellor'
            : 'your admission counsellor';
        $identity = $assistantName !== ''
            ? $assistantName.', the virtual counsellor'
            : 'your admission counsellor';

        return match ($intent) {
            'greeting' => "Hello! I'm {$greetingIdentity}. How can I help you today?",
            'acknowledgement' => "You're welcome! Let me know if you need help with anything else.",
            'closing' => 'Goodbye! Feel free to return whenever you need assistance.',
            'identity' => "I'm {$identity} for {$organizationName}. I can help with the verified topics supported by this service.",
            'help' => "I can help with verified information available for {$organizationName}, including admissions, fees, eligibility, documents, and services. What would you like to know?",
            default => throw new \LogicException('Unsupported conversational intent.'),
        };
    }
}

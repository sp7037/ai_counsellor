<?php

namespace Tests\Unit;

use App\Services\AI\WidgetKnowledgeFallbackHelper;
use Tests\TestCase;

class WidgetKnowledgeFallbackHelperTest extends TestCase
{
    public function test_empty_knowledge_reply_includes_contact_options_when_configured(): void
    {
        config([
            'widget.knowledge_fallback.enabled' => true,
            'widget.knowledge_fallback.email' => 'help@example.test',
            'widget.knowledge_fallback.whatsapp' => '+91-9000000000',
            'widget.knowledge_fallback.inquiry_form_url' => 'https://example.test/enquiry',
            'widget.knowledge_fallback.response_time' => '2 hours',
        ]);

        $helper = app(WidgetKnowledgeFallbackHelper::class);
        $reply = $helper->reply('franchise opportunities');

        $this->assertStringContainsString('help@example.test', $reply);
        $this->assertStringContainsString('9000000000', $reply);
        $this->assertStringContainsString('https://example.test/enquiry', $reply);
        $this->assertStringContainsString('2 hours', $reply);
        $this->assertStringContainsString('Contact our team by email; we aim to respond within', $reply);
        $this->assertStringContainsString('For a quicker response, contact us on WhatsApp:', $reply);
        $this->assertStringContainsString('use the enquiry form below:', $reply);
    }

    public function test_empty_knowledge_reply_is_neutral_without_configured_contacts(): void
    {
        config([
            'widget.knowledge_fallback.enabled' => true,
            'widget.knowledge_fallback.email' => '',
            'widget.knowledge_fallback.whatsapp' => '',
            'widget.knowledge_fallback.inquiry_form_url' => '',
        ]);

        $helper = app(WidgetKnowledgeFallbackHelper::class);
        $reply = $helper->reply('unknown topic');

        $this->assertStringContainsString('clarify the course or service', strtolower($reply));
        $this->assertStringNotContainsString('irme.in', strtolower($reply));
        $this->assertStringNotContainsString('whatsapp', strtolower($reply));
    }

    public function test_enhance_reply_clarifies_on_first_miss_instead_of_contact_dump(): void
    {
        config([
            'widget.knowledge_fallback.enabled' => true,
            'widget.knowledge_fallback.email' => 'help@example.test',
            'widget.knowledge_fallback.whatsapp' => '+91-9000000000',
            'widget.knowledge_fallback.inquiry_form_url' => 'https://example.test/enquiry',
            'knowledge.fallback.contact_after_failures' => 2,
            'knowledge.fallback.clarification_first' => true,
        ]);

        $helper = app(WidgetKnowledgeFallbackHelper::class);

        $enhanced = $helper->enhanceReplyIfNeeded(
            'The published knowledge does not list franchise details.',
            [],
            'I want a franchise',
            0,
        );

        $this->assertStringNotContainsString('help@example.test', $enhanced);
        $this->assertStringContainsStringIgnoringCase('course', $enhanced);
    }

    public function test_enhance_reply_keeps_contact_capture_prompt(): void
    {
        config(['widget.knowledge_fallback.enabled' => true]);

        $helper = app(WidgetKnowledgeFallbackHelper::class);

        $reply = 'May I know your name and mobile number for follow-up?';
        $enhanced = $helper->enhanceReplyIfNeeded($reply, [], 'hello');

        $this->assertSame($reply, $enhanced);
    }

    public function test_enhance_reply_uses_knowledge_when_ai_signals_gap_but_references_exist(): void
    {
        config(['widget.knowledge_fallback.enabled' => true]);

        $helper = app(WidgetKnowledgeFallbackHelper::class);

        $enhanced = $helper->enhanceReplyIfNeeded(
            'I do not have verified details on this topic in our chat knowledge base.',
            [[
                'title' => 'What is the syllabus PDF?',
                'excerpt' => 'Download the official syllabus PDF: https://example.test/documents/Syllabus.pdf',
            ]],
            'yes',
        );

        $this->assertStringContainsString('Syllabus.pdf', $enhanced);
        $this->assertStringNotContainsString('help@example.test', $enhanced);
    }
}

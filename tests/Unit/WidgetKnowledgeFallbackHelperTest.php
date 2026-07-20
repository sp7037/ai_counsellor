<?php

namespace Tests\Unit;

use App\Services\AI\WidgetKnowledgeFallbackHelper;
use Tests\TestCase;

class WidgetKnowledgeFallbackHelperTest extends TestCase
{
    public function test_empty_knowledge_reply_includes_contact_options(): void
    {
        config([
            'widget.knowledge_fallback.enabled' => true,
            'widget.knowledge_fallback.email' => 'info@irme.in',
            'widget.knowledge_fallback.whatsapp' => '+91-7037444888',
            'widget.knowledge_fallback.inquiry_form_url' => 'https://irme.in/enquiry.php',
            'widget.knowledge_fallback.response_time' => '2 hours',
        ]);

        $helper = app(WidgetKnowledgeFallbackHelper::class);
        $reply = $helper->reply('franchise opportunities');

        $this->assertStringContainsString('info@irme.in', $reply);
        $this->assertStringContainsString('7037444888', $reply);
        $this->assertStringContainsString('https://irme.in/enquiry.php', $reply);
        $this->assertStringContainsString('2 hours', $reply);
        $this->assertStringContainsString('Contact our team by email; we aim to respond within', $reply);
        $this->assertStringContainsString('For a quicker response, contact us on WhatsApp:', $reply);
        $this->assertStringContainsString('use the enquiry form below:', $reply);
        $this->assertStringNotContainsString('IRME Institute team', $reply);
    }

    public function test_enhance_reply_replaces_unhelpful_no_knowledge_answer(): void
    {
        config(['widget.knowledge_fallback.enabled' => true]);

        $helper = app(WidgetKnowledgeFallbackHelper::class);

        $enhanced = $helper->enhanceReplyIfNeeded(
            'The published knowledge does not list franchise details for IRME Institute.',
            [],
            'I want a franchise',
        );

        $this->assertStringContainsString('info@irme.in', $enhanced);
        $this->assertStringNotContainsString('published knowledge does not list', strtolower($enhanced));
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
                'title' => 'What is the CMS ED syllabus at IRME Institute?',
                'excerpt' => 'Download the official CMS ED syllabus PDF: https://irme.in/documents/Syllabus_CMSED.pdf',
            ]],
            'yes',
        );

        $this->assertStringContainsString('Syllabus_CMSED.pdf', $enhanced);
        $this->assertStringNotContainsString('info@irme.in', $enhanced);
    }
}

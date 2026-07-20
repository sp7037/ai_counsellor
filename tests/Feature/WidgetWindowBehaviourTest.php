<?php

namespace Tests\Feature;

use Tests\TestCase;

class WidgetWindowBehaviourTest extends TestCase
{
    public function test_widget_source_keeps_minimize_dismiss_and_session_state_separate(): void
    {
        $source = $this->widgetSource();

        $this->assertStringContainsString('function minimizeWidgetPanel()', $source);
        $this->assertStringContainsString('showLauncherAfterMinimize();', $source);
        $this->assertStringContainsString('function dismissCardLauncher()', $source);
        $this->assertStringContainsString('cardSnoozeDelayMs()', $source);
        $this->assertStringContainsString('clearCardReshowTimer();', $source);
        $this->assertStringContainsString('sessionStorageKey', $source);
        $this->assertStringNotContainsString('visitorHasSentMessage', $source);
        $this->assertMatchesRegularExpression(
            "/function minimizeWidgetPanel\(\).*?state\.open = false;.*?panel\.classList\.remove\('open'\);.*?showLauncherAfterMinimize\(\);/s",
            $source,
        );
        $this->assertDoesNotMatchRegularExpression(
            "/function minimizeWidgetPanel\(\).*?clearPersistedSession\(\).*?\n\s*}/s",
            $source,
        );
    }

    public function test_widget_source_restores_each_configured_launcher_mode_safely(): void
    {
        $source = $this->widgetSource();

        $this->assertStringContainsString("mode === 'circle'", $source);
        $this->assertStringContainsString("mode === 'card'", $source);
        $this->assertStringContainsString("mode === 'disabled'", $source);
        $this->assertStringContainsString('clearLauncherRevealTimer();', $source);
        $this->assertStringContainsString('launcherRevealTimer', $source);
        $this->assertStringContainsString('cardReshowTimer', $source);
        $this->assertMatchesRegularExpression(
            "/function dismissCardLauncher\(\).*?collapseCardLauncher\(\);.*?cardReshowTimer = setTimeout/s",
            $source,
        );
        $this->assertMatchesRegularExpression(
            "/function collapseCardLauncher\(\).*?clearCardReshowTimer\(\);/s",
            $source,
        );
        $this->assertStringContainsString('restoreCardCollapsedPreference();', $source);
        $this->assertStringContainsString('sessionStorage.getItem(`ac_widget_card_collapsed_${widgetKey}`)', $source);
    }

    public function test_widget_source_preserves_normal_size_and_adds_viewport_safe_expansion(): void
    {
        $source = $this->widgetSource();

        $this->assertStringContainsString('width: 340px;', $source);
        $this->assertStringContainsString('height: 480px;', $source);
        $this->assertStringContainsString('width: min(720px, calc(100vw - 40px));', $source);
        $this->assertStringContainsString('height: min(80vh, calc(100vh - 100px));', $source);
        $this->assertStringContainsString('height: calc(100dvh - 92px);', $source);
        $this->assertStringContainsString('min-height: 0; overflow-y: auto; overflow-x: hidden;', $source);
        $this->assertStringContainsString('#ac-widget-header { display: flex; flex-shrink: 0;', $source);
        $this->assertStringContainsString('#ac-widget-form { display: grid; flex-shrink: 0;', $source);
        $this->assertStringContainsString('function toggleExpandedPanel(panel, button)', $source);
        $this->assertStringContainsString('messages.scrollTop = previousScrollTop;', $source);
    }

    public function test_widget_source_renders_action_copy_and_clickable_cta_on_separate_rows(): void
    {
        $source = $this->widgetSource();

        $this->assertStringContainsString('ac-msg-action-item', $source);
        $this->assertStringContainsString('ac-msg-list-content', $source);
        $this->assertStringContainsString('flex-direction: column;', $source);
        $this->assertStringContainsString('class="ac-msg-email"', $source);
        $this->assertStringContainsString('class="ac-msg-tel"', $source);
        $this->assertStringContainsString('ac-msg-link-form', $source);
        $this->assertStringContainsString('overflow-wrap: anywhere;', $source);
        $this->assertStringContainsString('gap: 6px; width: 100%; box-sizing: border-box;', $source);
    }

    public function test_built_widget_contains_the_window_and_action_layout_fix(): void
    {
        $bundle = (string) file_get_contents(public_path('build/widget.js'));

        $this->assertNotSame('', $bundle);
        $this->assertStringContainsString('ac-msg-action-item', $bundle);
        $this->assertStringContainsString('720px', $bundle);
        $this->assertStringContainsString('100dvh - 92px', $bundle);
        $this->assertStringNotContainsString('sk-', $bundle);
    }

    private function widgetSource(): string
    {
        return (string) file_get_contents(resource_path('js/widget/embed.js'));
    }
}

(function () {
    const script = document.currentScript;
    const widgetKey = script?.dataset?.widgetKey;
    const gatewayBase = (script?.dataset?.gateway || '').replace(/\/$/, '');

    if (!widgetKey || !gatewayBase) {
        console.error('[AI Counsellor Widget] Missing data-widget-key or data-gateway.');
        return;
    }

    const sessionStorageKey = `ac_widget_session_${widgetKey}`;
    const expandedStorageKey = `ac_widget_expanded_${widgetKey}`;

    const state = {
        token: null,
        expiresAt: null,
        open: false,
        expanded: false,
        messages: [],
        loading: false,
        sending: false,
        typing: false,
        config: null,
        mode: 'ai',
        pollTimer: null,
        lastMessageUuid: null,
        handoffRequestUuid: null,
        visitorMessageCount: 0,
        handoffProminent: false,
        handoffOfferShown: false,
        showLocationChip: false,
        locationChipDismissed: false,
        sessionExpired: false,
        stickToBottom: true,
        archivedSession: false,
        handoffRequested: false,
        humanMode: false,
        humanJoined: false,
        activeCounsellorName: null,
        handoffRequestInFlight: false,
        teaserDismissed: false,
        unreadReplyCount: 0,
        originalDocumentTitle: document.title,
        titleFlashTimer: null,
        replyToastTimer: null,
        audioContext: null,
        teaserTimer: null,
        launcherRevealTimer: null,
        cardTimer: null,
        cardReshowTimer: null,
        cardVisible: false,
        cardCollapsed: false,
        launcherConfigured: false,
    };

    const HANDOFF_INTENT_PATTERNS = [
        /\b(?:talk|speak|chat|connect)\s+(?:to|with)\s+(?:a\s+)?(?:human|counsell?or|agent|person|staff)\b/i,
        /\b(?:human|real)\s+(?:counsell?or|agent|person|help|support)\b/i,
        /\b(?:call\s*me|callback|call\s*back|whatsapp|speak\s+to)\b/i,
        /\b(?:i\s+)?(?:want|need|prefer)\s+(?:a\s+)?(?:human|counsell?or|agent|person)\b/i,
    ];

    const FALLBACK_REPLY_MARKERS = [
        'temporarily unavailable',
        'try again shortly',
        'contact our team',
    ];

    const HUMAN_MODES = ['human'];
    const HUMAN_DISCLOSURE_MESSAGE = 'Human counsellor is assisting you now.';

    function persistSession(token, expiresAt) {
        try {
            sessionStorage.setItem(sessionStorageKey, JSON.stringify({ token, expiresAt }));
        } catch {
            // Ignore storage failures.
        }
    }

    function clearPersistedSession() {
        try {
            sessionStorage.removeItem(sessionStorageKey);
        } catch {
            // Ignore storage failures.
        }
    }

    function restorePersistedSession() {
        try {
            const raw = sessionStorage.getItem(sessionStorageKey);
            if (!raw) {
                return null;
            }

            const parsed = JSON.parse(raw);
            const token = typeof parsed?.token === 'string' ? parsed.token : null;
            const expiresAt = typeof parsed?.expiresAt === 'string' ? parsed.expiresAt : null;

            if (!token) {
                clearPersistedSession();

                return null;
            }

            if (expiresAt && Number.isFinite(Date.parse(expiresAt)) && Date.parse(expiresAt) <= Date.now()) {
                clearPersistedSession();

                return null;
            }

            return { token, expiresAt };
        } catch {
            clearPersistedSession();

            return null;
        }
    }

    function loadExpandedPreference() {
        try {
            return localStorage.getItem(expandedStorageKey) === '1';
        } catch {
            return false;
        }
    }

    function persistExpandedPreference() {
        try {
            localStorage.setItem(expandedStorageKey, state.expanded ? '1' : '0');
        } catch {
            // Ignore storage failures.
        }
    }

    function baseStyles(primary, position) {
        const launcherPrimary = primary || '#2563EB';
        const horizontal = position === 'bottom_left' ? 'left: 20px; right: auto;' : 'right: 20px; left: auto;';
        const teaserHorizontal = position === 'bottom_left' ? 'left: 68px; right: auto;' : 'right: 68px; left: auto;';
        return `
        #ac-widget-root { position: fixed; bottom: 20px; ${horizontal} z-index: 2147483000; font-family: system-ui, -apple-system, sans-serif; --launcher-primary: ${launcherPrimary}; --launcher-primary-deep: #1E3A8A; --launcher-gold: #D4AF37; --launcher-gold-soft: #F5C542; --launcher-maroon: #991B1B; --launcher-card-bg: linear-gradient(135deg, #FFFFFF 0%, #F8FAFC 55%, #EFF6FF 100%); }
        #ac-widget-toggle { width: 56px; height: 56px; border-radius: 999px; border: none; background: ${primary}; color: #fff; cursor: pointer; box-shadow: 0 8px 24px rgba(0,0,0,.2); font-size: 15px; font-weight: 700; padding: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; }
        #ac-widget-toggle-badge { display: flex; width: 42px; height: 42px; border-radius: 999px; background: #ffffff; box-shadow: 0 2px 6px rgba(0,0,0,.25), 0 0 0 1px rgba(255,255,255,.85); box-sizing: border-box; padding: 6px; align-items: center; justify-content: center; }
        #ac-widget-toggle-badge.ac-loading { animation: ac-badge-pulse 1.4s ease-in-out infinite; }
        #ac-widget-toggle-badge img { width: 100%; height: 100%; max-width: 27px; max-height: 27px; object-fit: contain; display: none; }
        #ac-widget-toggle-fallback { display: none; align-items: center; justify-content: center; line-height: 1; color: #fff; font-size: 15px; font-weight: 700; }
        @keyframes ac-badge-pulse { 0%, 100% { opacity: .5; } 50% { opacity: 1; } }
        #ac-widget-teaser { position: absolute; bottom: 13px; ${teaserHorizontal} max-width: 220px; padding: 8px 13px; border-radius: 999px; background: #ffffff; color: #0f172a; font-size: 12px; font-weight: 600; line-height: 1.2; box-shadow: 0 6px 20px rgba(0,0,0,.18); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; opacity: 0; transform: translateX(6px); pointer-events: none; transition: opacity .25s ease, transform .25s ease; }
        #ac-widget-teaser.visible { opacity: 1; transform: translateX(0); }
        #ac-widget-panel { display: none; width: 340px; max-width: calc(100vw - 24px); height: 480px; margin-bottom: 12px; border-radius: 14px; overflow: hidden; background: #111827; color: #f9fafb; box-shadow: 0 12px 40px rgba(0,0,0,.35); box-sizing: border-box; flex-direction: column; transition: width .2s ease, height .2s ease; }
        #ac-widget-panel.open { display: flex; }
        #ac-widget-panel.expanded { width: min(720px, calc(100vw - 40px)); height: min(80vh, calc(100vh - 100px)); }
        #ac-widget-header { display: flex; flex-shrink: 0; align-items: center; justify-content: space-between; gap: 8px; padding: 9px 12px; background: #1f2937; border-bottom: 1px solid #374151; }
        .ac-header-brand { display: flex; align-items: center; gap: 10px; min-width: 0; flex: 1; }
        #ac-widget-avatar { width: 30px; height: 30px; border-radius: 10px; border: 1px solid rgba(255,255,255,.16); background: linear-gradient(160deg, rgba(255,255,255,.16), rgba(255,255,255,.04)); box-shadow: 0 6px 20px rgba(0,0,0,.25); display: flex; align-items: center; justify-content: center; color: #e5e7eb; font-size: 12px; font-weight: 700; flex-shrink: 0; overflow: hidden; }
        #ac-widget-avatar img { width: 100%; height: 100%; object-fit: cover; display: none; }
        #ac-widget-avatar span { display: inline-flex; }
        #ac-widget-title { font-weight: 600; font-size: 14px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .ac-header-actions { display: flex; gap: 4px; flex-shrink: 0; }
        .ac-icon-btn { width: 30px; height: 30px; border: none; border-radius: 8px; background: transparent; color: #d1d5db; cursor: pointer; font-size: 16px; line-height: 1; }
        .ac-icon-btn:hover { background: #374151; color: #fff; }
        #ac-widget-messages { flex: 1; min-height: 0; overflow-y: auto; overflow-x: hidden; padding: 12px; display: flex; flex-direction: column; gap: 8px; scroll-behavior: smooth; scrollbar-width: thin; scrollbar-color: #4b5563 transparent; }
        #ac-widget-messages::-webkit-scrollbar { width: 6px; }
        #ac-widget-messages::-webkit-scrollbar-track { background: transparent; }
        #ac-widget-messages::-webkit-scrollbar-thumb { background: #4b5563; border-radius: 999px; }
        #ac-widget-messages::-webkit-scrollbar-thumb:hover { background: #6b7280; }
        .ac-msg { max-width: 88%; padding: 9px 11px; border-radius: 12px; font-size: 13px; line-height: 1.45; word-break: break-word; }
        .ac-msg.visitor { white-space: pre-wrap; }
        .ac-msg.system, .ac-msg.assistant, .ac-msg.counsellor { white-space: normal; }
        .ac-msg.system, .ac-msg.assistant { align-self: flex-start; background: linear-gradient(145deg, #2d3748 0%, #3f4a5c 100%); color: #f3f4f6; border: 1px solid rgba(148, 163, 184, 0.18); border-bottom-left-radius: 4px; padding: 12px 14px; box-shadow: 0 2px 10px rgba(0,0,0,.14); }
        .ac-msg.counsellor { align-self: flex-start; background: linear-gradient(145deg, #064e3b 0%, #065f46 100%); color: #ecfdf5; border: 1px solid rgba(52, 211, 153, 0.22); border-bottom-left-radius: 4px; padding: 12px 14px; box-shadow: 0 2px 10px rgba(0,0,0,.14); }
        .ac-msg-rich { display: flex; flex-direction: column; gap: 8px; }
        .ac-msg-lead { margin: 0; font-size: 13px; line-height: 1.55; color: inherit; }
        .ac-msg-list { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 6px; }
        .ac-msg-list li { display: grid; grid-template-columns: 16px minmax(0, 1fr); gap: 8px; align-items: start; margin: 0; padding: 7px 9px; border-radius: 8px; background: rgba(15, 23, 42, 0.28); border-left: 3px solid ${primary}; font-size: 12.5px; line-height: 1.5; color: #e5e7eb; }
        .ac-msg.counsellor .ac-msg-list li { background: rgba(6, 78, 59, 0.35); border-left-color: #34d399; color: #d1fae5; }
        .ac-msg-list li::before { content: "✓"; flex-shrink: 0; width: 16px; height: 16px; display: inline-flex; align-items: center; justify-content: center; border-radius: 999px; background: rgba(147, 197, 253, 0.18); color: #93c5fd; font-size: 10px; font-weight: 700; margin-top: 1px; }
        .ac-msg.counsellor .ac-msg-list li::before { background: rgba(52, 211, 153, 0.2); color: #6ee7b7; }
        .ac-msg-list-content { min-width: 0; overflow-wrap: anywhere; word-break: normal; }
        .ac-msg-action-item .ac-msg-list-content { display: flex; flex-direction: column; align-items: flex-start; gap: 6px; width: 100%; box-sizing: border-box; }
        .ac-msg-followup { margin: 2px 0 0; padding-top: 8px; border-top: 1px solid rgba(148, 163, 184, 0.22); font-size: 12.5px; line-height: 1.5; color: #cbd5e1; }
        .ac-msg.counsellor .ac-msg-followup { color: #a7f3d0; border-top-color: rgba(52, 211, 153, 0.25); }
        .ac-msg-highlight { color: #fde68a; font-weight: 600; background: rgba(245, 158, 11, 0.16); padding: 1px 5px; border-radius: 4px; white-space: nowrap; }
        .ac-msg-content a { text-decoration: none !important; color: inherit; }
        .ac-msg a.ac-msg-link { display: inline-flex; align-items: center; gap: 5px; margin: 3px 6px 3px 0; padding: 6px 11px; border-radius: 999px; font-size: 12px; font-weight: 600; line-height: 1.25; text-decoration: none; word-break: normal; vertical-align: middle; transition: transform .15s ease, box-shadow .15s ease, background .15s ease, border-color .15s ease; box-shadow: 0 1px 4px rgba(0,0,0,.14); cursor: pointer; max-width: 100%; min-width: 0; }
        .ac-msg a.ac-msg-link:hover { transform: translateY(-1px); box-shadow: 0 4px 10px rgba(0,0,0,.2); }
        .ac-msg-link-icon { display: inline-flex; align-items: center; justify-content: center; width: 16px; height: 16px; border-radius: 999px; font-size: 10px; font-weight: 700; flex-shrink: 0; background: rgba(255,255,255,.14); }
        .ac-msg-link-text { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: min(220px, 100%); min-width: 0; }
        .ac-msg a.ac-msg-link-form { background: linear-gradient(135deg, rgba(16, 185, 129, 0.24) 0%, rgba(5, 150, 105, 0.32) 100%); color: #a7f3d0; border: 1px solid rgba(52, 211, 153, 0.42); }
        .ac-msg a.ac-msg-link-form:hover { background: linear-gradient(135deg, rgba(16, 185, 129, 0.34) 0%, rgba(5, 150, 105, 0.42) 100%); color: #d1fae5; border-color: rgba(110, 231, 183, 0.55); }
        .ac-msg a.ac-msg-link-download { background: linear-gradient(135deg, rgba(245, 158, 11, 0.22) 0%, rgba(217, 119, 6, 0.3) 100%); color: #fde68a; border: 1px solid rgba(251, 191, 36, 0.45); }
        .ac-msg a.ac-msg-link-download:hover { background: linear-gradient(135deg, rgba(245, 158, 11, 0.32) 0%, rgba(217, 119, 6, 0.4) 100%); color: #fef3c7; border-color: rgba(252, 211, 77, 0.58); }
        .ac-msg a.ac-msg-link-external { background: linear-gradient(135deg, rgba(37, 99, 235, 0.22) 0%, rgba(29, 78, 216, 0.3) 100%); color: #bfdbfe; border: 1px solid rgba(147, 197, 253, 0.4); }
        .ac-msg a.ac-msg-link-external:hover { background: linear-gradient(135deg, rgba(37, 99, 235, 0.32) 0%, rgba(29, 78, 216, 0.4) 100%); color: #dbeafe; border-color: rgba(191, 219, 254, 0.55); }
        .ac-msg a.ac-msg-tel { display: inline-flex; align-items: center; gap: 4px; margin: 2px 4px 2px 0; padding: 4px 9px; border-radius: 999px; color: #86efac; text-decoration: none; font-weight: 600; font-size: 12px; background: rgba(34, 197, 94, 0.16); border: 1px solid rgba(134, 239, 172, 0.35); }
        .ac-msg a.ac-msg-tel:hover { color: #bbf7d0; background: rgba(34, 197, 94, 0.26); border-color: rgba(134, 239, 172, 0.5); }
        .ac-msg a.ac-msg-email { display: inline-flex; align-items: center; margin: 2px 4px 2px 0; padding: 4px 9px; border-radius: 999px; color: #bfdbfe; text-decoration: none; font-weight: 600; font-size: 12px; background: rgba(37, 99, 235, 0.16); border: 1px solid rgba(147, 197, 253, 0.35); max-width: 100%; overflow-wrap: anywhere; }
        .ac-msg a.ac-msg-email:hover { color: #dbeafe; background: rgba(37, 99, 235, 0.26); border-color: rgba(191, 219, 254, 0.5); }
        .ac-msg-action-item .ac-msg-link, .ac-msg-action-item .ac-msg-tel, .ac-msg-action-item .ac-msg-email { display: inline-flex; align-self: flex-start; margin: 0; max-width: 100%; min-height: 40px; box-sizing: border-box; }
        .ac-msg-action-item .ac-msg-tel { white-space: nowrap; }
        .ac-msg.visitor a.ac-msg-link { color: #fff; border-color: rgba(255,255,255,.35); }
        .ac-msg.visitor a.ac-msg-link-form { background: rgba(255,255,255,.18); }
        .ac-msg.visitor a.ac-msg-link-form:hover { background: rgba(255,255,255,.28); color: #fff; }
        .ac-msg.visitor a.ac-msg-link-download { background: rgba(255,255,255,.16); }
        .ac-msg.visitor a.ac-msg-link-download:hover { background: rgba(255,255,255,.26); color: #fff; }
        .ac-msg.visitor a.ac-msg-link-external { background: rgba(255,255,255,.14); }
        .ac-msg.visitor a.ac-msg-link-external:hover { background: rgba(255,255,255,.24); color: #fff; }
        .ac-msg.visitor a.ac-msg-tel { color: #fff; background: rgba(255,255,255,.14); border-color: rgba(255,255,255,.32); }
        .ac-msg.visitor a.ac-msg-tel:hover { background: rgba(255,255,255,.22); color: #fff; }
        .ac-msg.visitor { align-self: flex-end; background: ${primary}; color: #fff; border-bottom-right-radius: 4px; box-shadow: 0 2px 10px rgba(0,0,0,.12); }
        .ac-msg.archived { opacity: 0.72; }
        .ac-msg.session-divider { align-self: center; max-width: 100%; background: transparent; color: #9ca3af; font-size: 11px; padding: 4px 0; text-align: center; }
        .ac-typing { align-self: flex-start; display: inline-flex; align-items: center; gap: 6px; padding: 9px 12px; border-radius: 12px; background: #374151; color: #d1d5db; font-size: 12px; }
        .ac-typing-dots { display: inline-flex; gap: 3px; }
        .ac-typing-dots span { width: 5px; height: 5px; border-radius: 999px; background: #9ca3af; animation: ac-bounce 1.2s infinite ease-in-out; }
        .ac-typing-dots span:nth-child(2) { animation-delay: .15s; }
        .ac-typing-dots span:nth-child(3) { animation-delay: .3s; }
        @keyframes ac-bounce { 0%, 80%, 100% { transform: translateY(0); opacity: .5; } 40% { transform: translateY(-4px); opacity: 1; } }
        #ac-widget-handoff-subtle { display: none; flex-shrink: 0; margin: 0; padding: 4px 10px; border-radius: 999px; border: 1px solid #334155; background: #1e293b; color: #cbd5e1; font-size: 11px; font-weight: 500; text-align: left; cursor: pointer; width: fit-content; max-width: 60%; }
        #ac-widget-handoff-subtle:hover { background: #263447; border-color: #475569; color: #f1f5f9; }
        #ac-widget-handoff-subtle::before { content: "⌁"; margin-right: 6px; font-size: 11px; opacity: .85; }
        #ac-human-transfer { display: none; margin: 0 12px 8px; border: none; border-radius: 8px; background: ${primary}; color: #fff; padding: 9px 12px; cursor: pointer; font-size: 13px; font-weight: 500; width: calc(100% - 24px); }
        #ac-human-transfer.prominent { display: block; }
        #ac-widget-location-chip { display: none; margin: 0 12px 6px; padding: 4px 10px; border-radius: 999px; border: 1px solid #334155; background: #1e293b; color: #cbd5e1; font-size: 11px; font-weight: 500; cursor: pointer; width: fit-content; }
        #ac-widget-location-chip:hover { background: #263447; border-color: #475569; color: #f1f5f9; }
        #ac-widget-handoff-status { display: none; margin: 0 12px 8px; padding: 6px 10px; border-radius: 999px; font-size: 11px; font-weight: 500; width: fit-content; max-width: calc(100% - 24px); }
        #ac-widget-handoff-status.waiting { background: #1e293b; border: 1px solid #334155; color: #cbd5e1; }
        #ac-widget-handoff-status.waiting::before { content: "◌"; margin-right: 6px; opacity: .85; }
        #ac-widget-handoff-status.joined { background: #064e3b; border: 1px solid #065f46; color: #d1fae5; }
        #ac-widget-handoff-status.joined::before { content: "●"; margin-right: 6px; color: #34d399; font-size: 9px; }
        #ac-widget-recovery { display: none; margin: 0 12px 8px; padding: 10px; border-radius: 10px; background: #1f2937; border: 1px solid #374151; font-size: 12px; color: #d1d5db; }
        #ac-widget-recovery p { margin: 0 0 8px; }
        #ac-widget-recovery button { border: none; border-radius: 8px; background: ${primary}; color: #fff; padding: 8px 12px; cursor: pointer; font-size: 12px; font-weight: 500; }
        #ac-widget-form { display: grid; flex-shrink: 0; gap: 6px; padding: 8px 12px 10px; border-top: 1px solid #374151; }
        #ac-offline-form { flex-shrink: 0; }
        #ac-widget-input, #ac-offline-name, #ac-offline-email, #ac-offline-message { width: 100%; border: 1px solid #4b5563; background: #0f172a; color: #fff; border-radius: 10px; padding: 9px 10px; font-size: 13px; box-sizing: border-box; resize: none; }
        #ac-widget-input:focus { outline: 2px solid ${primary}33; border-color: ${primary}; }
        #ac-widget-send, #ac-offline-submit { border: none; border-radius: 10px; background: ${primary}; color: #fff; padding: 9px 12px; cursor: pointer; font-size: 13px; font-weight: 500; }
        #ac-widget-send:disabled { opacity: .55; cursor: not-allowed; }
        #ac-widget-error { color: #fca5a5; font-size: 12px; padding: 0 12px 6px; min-height: 0; }
        #ac-widget-error.ac-status-success { color: #86efac; }
        #ac-widget-location-chip:disabled { opacity: 0.6; cursor: wait; }
        #ac-widget-reply-toast { display: none; position: absolute; bottom: 68px; right: 0; width: min(300px, calc(100vw - 32px)); padding: 12px 12px 10px; border-radius: 14px; background: linear-gradient(145deg, #1e293b 0%, #111827 100%); border: 1px solid rgba(147, 197, 253, 0.35); box-shadow: 0 14px 36px rgba(0,0,0,.35); color: #f8fafc; z-index: 2147483001; animation: ac-toast-in .28s ease-out; }
        #ac-widget-root.ac-position-left #ac-widget-reply-toast { right: auto; left: 0; }
        #ac-widget-reply-toast.visible { display: block; }
        #ac-widget-reply-toast-title { font-size: 12px; font-weight: 700; letter-spacing: .02em; text-transform: uppercase; color: #93c5fd; margin: 0 24px 6px 0; }
        #ac-widget-reply-toast-body { margin: 0 0 10px; font-size: 13px; line-height: 1.45; color: #e2e8f0; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
        #ac-widget-reply-toast-open { border: none; border-radius: 8px; background: ${primary}; color: #fff; padding: 7px 10px; font-size: 12px; font-weight: 600; cursor: pointer; width: 100%; }
        #ac-widget-reply-toast-close { position: absolute; top: 8px; right: 8px; width: 24px; height: 24px; border: none; border-radius: 999px; background: rgba(148, 163, 184, 0.16); color: #cbd5e1; cursor: pointer; font-size: 16px; line-height: 1; }
        #ac-widget-toggle-badge.ac-unread::after { content: ""; position: absolute; top: -1px; right: -1px; width: 10px; height: 10px; border-radius: 999px; background: #f87171; border: 2px solid #fff; box-shadow: 0 0 0 1px rgba(0,0,0,.12); }
        #ac-widget-toggle-badge { position: relative; }
        @keyframes ac-toast-in { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }
        /* Status row only when human disclosure or an active handoff CTA needs it. */
        #ac-widget-statusbar { display: none; align-items: center; justify-content: space-between; gap: 8px; padding: 0 12px 2px; }
        #ac-widget-statusbar.visible { display: flex; }
        #ac-widget-disclosure { flex: 1; min-width: 0; font-size: 11px; color: #9ca3af; line-height: 1.3; }
        #ac-widget-disclosure:empty { display: none; }
        /* Powered-by is rendered as a very tiny footer at the bottom edge and never consumes message space. */
        #ac-widget-powered-by { display: none; padding: 3px 12px 5px; color: #6b7280; font-size: 9px; line-height: 1.1; text-align: center; }
        #ac-widget-powered-by.visible { display: block; }
        #ac-widget-powered-by .ac-powered-chip { display: inline-flex; align-items: center; gap: 5px; padding: 0; background: transparent; }
        #ac-widget-powered-by img { width: 11px; height: 11px; object-fit: contain; border-radius: 3px; opacity: .8; }
        #ac-widget-card { display: none; position: absolute; bottom: 0; right: 0; width: min(480px, calc(100vw - 32px)); max-width: 520px; padding: 2px; border-radius: 20px; background: linear-gradient(120deg, var(--launcher-primary-deep) 0%, var(--launcher-primary) 22%, var(--launcher-gold-soft) 46%, var(--launcher-primary) 68%, var(--launcher-maroon) 84%, var(--launcher-primary-deep) 100%); background-size: 320% 320%; animation: ac-card-border-flow 8s ease-in-out infinite; box-shadow: 0 20px 50px rgba(15, 23, 42, 0.18); overflow: hidden; padding-bottom: calc(2px + env(safe-area-inset-bottom, 0px)); isolation: isolate; box-sizing: border-box; }
        #ac-widget-card.visible { display: block; }
        #ac-widget-card.ac-position-left { right: auto; left: 0; }
        #ac-widget-card-inner { position: relative; border-radius: 18px; background: var(--launcher-card-bg); overflow: hidden; }
        #ac-widget-card-inner::before { content: ""; position: absolute; top: -28px; left: -28px; width: 120px; height: 120px; border-radius: 999px; background: radial-gradient(circle, rgba(37, 99, 235, 0.14) 0%, rgba(37, 99, 235, 0) 72%); pointer-events: none; z-index: 0; }
        #ac-widget-card-inner::after { content: ""; position: absolute; right: -24px; bottom: -24px; width: 110px; height: 110px; border-radius: 999px; background: radial-gradient(circle, rgba(153, 27, 27, 0.1) 0%, rgba(212, 175, 55, 0.06) 42%, rgba(255, 255, 255, 0) 72%); pointer-events: none; z-index: 0; }
        #ac-widget-card-close { position: absolute; top: 10px; right: 10px; width: 30px; height: 30px; border: 1px solid rgba(148, 163, 184, 0.28); border-radius: 999px; background: rgba(255, 255, 255, 0.88); color: #64748b; cursor: pointer; font-size: 18px; line-height: 1; z-index: 3; display: inline-flex; align-items: center; justify-content: center; transition: background 0.2s ease, color 0.2s ease, border-color 0.2s ease; box-shadow: 0 2px 8px rgba(15, 23, 42, 0.06); }
        #ac-widget-card-close:hover { background: #ffffff; color: #0f172a; border-color: rgba(37, 99, 235, 0.22); }
        #ac-widget-card-body { position: relative; z-index: 1; display: grid; grid-template-columns: 170px minmax(0, 1fr); gap: 18px; padding: 20px 22px 20px 20px; align-items: start; box-sizing: border-box; }
        #ac-widget-card-left { display: flex; flex-direction: column; align-items: stretch; gap: 10px; align-self: start; width: 150px; max-width: 100%; margin-top: -1px; }
        #ac-widget-card-image-wrap { width: 150px; height: 145px; max-width: 100%; border-radius: 16px; overflow: hidden; background: linear-gradient(160deg, #ffffff 0%, #eff6ff 100%); flex-shrink: 0; border: 1px solid rgba(37, 99, 235, 0.18); box-shadow: 0 10px 24px rgba(30, 58, 138, 0.13); padding: 3px; box-sizing: border-box; }
        #ac-widget-card-image { width: 100%; height: 100%; object-fit: cover; object-position: center top; display: block; border-radius: 13px; }
        #ac-widget-card-image-fallback { width: 100%; height: 100%; display: none; align-items: center; justify-content: center; font-size: 30px; font-weight: 700; color: var(--launcher-primary); background: linear-gradient(160deg, #eff6ff, #dbeafe); border-radius: 13px; }
        #ac-widget-card-copy { min-width: 0; display: grid; gap: 7px; padding: 0 26px 0 0; align-content: start; }
        #ac-widget-card-title { font-size: 15px; font-weight: 800; line-height: 1.3; color: #0f172a; letter-spacing: -0.01em; }
        #ac-widget-card-subtitle { font-size: 12px; line-height: 1.55; color: #475569; }
        #ac-widget-card-trust { display: none; align-items: center; gap: 6px; font-size: 11px; line-height: 1.35; color: #64748b; font-weight: 500; }
        #ac-widget-card-trust:not(:empty) { display: inline-flex; }
        #ac-widget-card-trust::before { content: "✓"; display: inline-flex; align-items: center; justify-content: center; width: 16px; height: 16px; border-radius: 999px; background: rgba(37, 99, 235, 0.1); color: var(--launcher-primary); font-size: 10px; font-weight: 700; flex-shrink: 0; }
        #ac-widget-card-cta { position: relative; border: none; border-radius: 11px; background: linear-gradient(135deg, var(--launcher-primary) 0%, var(--launcher-primary-deep) 100%); color: #fff; padding: 10px 10px; font-size: 11px; font-weight: 700; cursor: pointer; width: 100%; max-width: 150px; margin-top: 0; box-shadow: 0 8px 20px rgba(37, 99, 235, 0.28); transition: box-shadow 0.2s ease, filter 0.2s ease; letter-spacing: 0.01em; text-align: center; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        #ac-widget-card-cta::after { content: ""; position: absolute; top: 0; left: -120%; width: 60%; height: 100%; background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.22), transparent); animation: ac-cta-shine 5s ease-in-out infinite; pointer-events: none; }
        #ac-widget-card-cta:hover { box-shadow: 0 10px 24px rgba(37, 99, 235, 0.34); filter: brightness(1.03); }
        #ac-widget-card.ac-animate-slide-up.visible { animation: ac-card-slide-up 0.45s ease-out; }
        #ac-widget-card-cta.ac-animate-pulse { animation: ac-card-cta-pulse 2.8s ease-in-out infinite; }
        #ac-widget-card.ac-animate-bounce-once.visible { animation: ac-card-bounce-once 0.7s ease-out; }
        @keyframes ac-card-border-flow { 0%, 100% { background-position: 0% 50%; } 50% { background-position: 100% 50%; } }
        @keyframes ac-card-slide-up { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes ac-card-cta-pulse { 0%, 100% { transform: scale(1); box-shadow: 0 8px 20px rgba(37, 99, 235, 0.28); } 50% { transform: scale(1.015); box-shadow: 0 10px 24px rgba(37, 99, 235, 0.34); } }
        @keyframes ac-card-bounce-once { 0% { transform: translateY(10px); opacity: 0; } 60% { transform: translateY(-3px); opacity: 1; } 100% { transform: translateY(0); } }
        @keyframes ac-cta-shine { 0%, 100% { left: -120%; } 45%, 55% { left: 130%; } }
        #ac-widget-card.ac-compact { width: auto; max-width: none; animation: none !important; }
        #ac-widget-card.ac-compact #ac-widget-card-close { display: none; }
        #ac-widget-card.ac-compact #ac-widget-card-copy { display: none !important; }
        #ac-widget-card.ac-compact #ac-widget-card-body { display: flex; flex-direction: column; align-items: stretch; grid-template-columns: unset; grid-template-areas: unset; padding: 12px; gap: 10px; width: auto; }
        #ac-widget-card.ac-compact #ac-widget-card-left { display: flex !important; flex-direction: column; width: 136px; max-width: none; margin-top: 0; align-self: center; }
        #ac-widget-card.ac-compact #ac-widget-card-image-wrap { width: 136px; height: 132px; max-width: none; }
        #ac-widget-card.ac-compact #ac-widget-card-cta { width: 100%; max-width: none; white-space: normal; line-height: 1.3; padding: 10px 8px; font-size: 10px; min-height: 0; border-radius: 11px; }
        @media (hover: hover) and (pointer: fine) {
            #ac-widget-card-cta:hover { transform: translateY(-1px); }
            #ac-widget-card-close:hover { transform: translateY(-1px); }
        }
        @media (prefers-reduced-motion: reduce) {
            #ac-widget-card, #ac-widget-card.ac-animate-slide-up.visible, #ac-widget-card.ac-animate-bounce-once.visible { animation: none !important; background: linear-gradient(120deg, rgba(30, 58, 138, 0.55), rgba(37, 99, 235, 0.45), rgba(212, 175, 55, 0.35)); transition: none !important; }
            #ac-widget-card-cta, #ac-widget-card-cta::after, #ac-widget-card-close { animation: none !important; transition: none !important; }
            #ac-widget-card-cta:hover, #ac-widget-card-close:hover { transform: none !important; }
        }
        @media (max-width: 640px) {
            #ac-widget-root { bottom: 12px; right: 12px; left: 12px; }
            #ac-widget-teaser { display: none; }
            #ac-widget-card { width: calc(100vw - 24px); max-width: none; }
            #ac-widget-card-body { grid-template-columns: 84px minmax(0, 1fr); grid-template-rows: auto auto; grid-template-areas: "image copy" "cta cta"; gap: 10px 11px; padding: 13px 13px calc(13px + env(safe-area-inset-bottom, 0px)) 12px; align-items: start; }
            #ac-widget-card-left { display: contents; margin-top: 0; width: auto; max-width: none; }
            #ac-widget-card-image-wrap { grid-area: image; width: 84px; height: 84px; max-width: 84px; border-radius: 14px; padding: 3px; box-shadow: 0 8px 20px rgba(30, 58, 138, 0.12); }
            #ac-widget-card-image, #ac-widget-card-image-fallback { border-radius: 11px; }
            #ac-widget-card-image-fallback { font-size: 22px; }
            #ac-widget-card-copy { grid-area: copy; padding: 0 22px 0 0; gap: 5px; }
            #ac-widget-card-title { font-size: 14px; }
            #ac-widget-card-subtitle { font-size: 11px; line-height: 1.5; }
            #ac-widget-card-cta { grid-area: cta; width: 100%; max-width: none; border-radius: 999px; padding: 11px 14px; min-height: 42px; font-size: 12px; }
            #ac-widget-card.ac-compact { width: auto; max-width: calc(100vw - 24px); }
            #ac-widget-card.ac-compact #ac-widget-card-body { display: flex; flex-direction: column; padding: 12px; gap: 10px; }
            #ac-widget-card.ac-compact #ac-widget-card-left { display: flex !important; width: 120px; align-self: center; }
            #ac-widget-card.ac-compact #ac-widget-card-image-wrap { width: 120px; height: 116px; max-width: none; grid-area: unset; }
            #ac-widget-card.ac-compact #ac-widget-card-cta { grid-area: unset; border-radius: 11px; font-size: 10px; padding: 10px 8px; min-height: 0; }
            #ac-widget-panel.open { width: 100%; max-width: 100%; height: min(72vh, 560px); }
            #ac-widget-panel.expanded.open { width: 100%; max-width: 100%; height: calc(100vh - 92px); height: calc(100dvh - 92px); margin-bottom: 8px; border-radius: 12px; }
        }
    `;
    }

    function injectStyles(config) {
        const branding = config?.branding || {};
        const styleId = 'ac-widget-styles';
        let el = document.getElementById(styleId);
        if (!el) {
            el = document.createElement('style');
            el.id = styleId;
            document.head.appendChild(el);
        }
        el.textContent = baseStyles(branding.primary_color || '#2563eb', branding.widget_position || 'bottom_right');
    }

    function assistantLabel() {
        const branding = state.config?.branding || {};
        return branding.assistant_name || branding.display_name || 'AI Counsellor';
    }

    function assistantInitials() {
        const name = assistantLabel().trim();
        if (name === '') {
            return 'AI';
        }

        const parts = name.split(/\s+/).filter(Boolean);
        if (parts.length === 1) {
            return parts[0].slice(0, 2).toUpperCase();
        }

        return `${parts[0][0] || ''}${parts[1][0] || ''}`.toUpperCase();
    }

    // Floating launcher logo: try the platform-controlled launcher logo first, then the tenant
    // logo, then fall back to the assistant initials ("AI"). Image load errors advance the chain.
    function applyLauncher() {
        const badge = document.getElementById('ac-widget-toggle-badge');
        const logo = document.getElementById('ac-widget-toggle-logo');
        const fallback = document.getElementById('ac-widget-toggle-fallback');
        if (!badge || !logo || !fallback) {
            return;
        }

        fallback.textContent = assistantInitials() || 'AI';

        const launcher = state.config?.launcher || {};
        const tenantLogo = state.config?.branding?.logo_url || null;
        const candidates = [];
        if (typeof launcher.logo_url === 'string' && launcher.logo_url.trim() !== '') {
            candidates.push(launcher.logo_url.trim());
        }
        if (tenantLogo) {
            candidates.push(tenantLogo);
        }

        // Only fall back to initials/"AI" when logo sources are genuinely unavailable or fail.
        const showFallback = () => {
            logo.onload = null;
            logo.onerror = null;
            logo.removeAttribute('src');
            logo.style.display = 'none';
            badge.classList.remove('ac-loading');
            badge.style.display = 'none';
            fallback.style.display = 'inline-flex';
        };

        let index = 0;
        const tryNext = () => {
            if (index >= candidates.length) {
                showFallback();

                return;
            }

            const url = candidates[index];
            index += 1;
            logo.onload = () => {
                badge.classList.remove('ac-loading');
                badge.style.display = 'flex';
                logo.style.display = 'block';
                fallback.style.display = 'none';
            };
            logo.onerror = () => {
                tryNext();
            };
            logo.src = url;
        };

        if (candidates.length === 0) {
            showFallback();

            return;
        }

        // Keep the subtle white badge placeholder (no "AI" flash) while the logo loads.
        badge.classList.add('ac-loading');
        badge.style.display = 'flex';
        fallback.style.display = 'none';
        tryNext();
    }

    function teaserText() {
        return state.config?.launcher?.teaser_text || 'Ask AI Counsellor';
    }

    function applyTeaserText() {
        const teaser = document.getElementById('ac-widget-teaser');
        const text = teaserText();
        if (teaser) {
            teaser.textContent = text;
        }
        const toggle = document.getElementById('ac-widget-toggle');
        if (toggle) {
            toggle.setAttribute('title', text);
        }
    }

    function showTeaser(autoHideMs = 7000) {
        const teaser = document.getElementById('ac-widget-teaser');
        if (!teaser || state.open) {
            return;
        }

        teaser.classList.add('visible');
        if (state.teaserTimer) {
            clearTimeout(state.teaserTimer);
            state.teaserTimer = null;
        }
        if (autoHideMs) {
            state.teaserTimer = setTimeout(hideTeaser, autoHideMs);
        }
    }

    function hideTeaser() {
        const teaser = document.getElementById('ac-widget-teaser');
        if (teaser) {
            teaser.classList.remove('visible');
        }
        if (state.teaserTimer) {
            clearTimeout(state.teaserTimer);
            state.teaserTimer = null;
        }
    }

    function clearLauncherRevealTimer() {
        if (state.launcherRevealTimer) {
            clearTimeout(state.launcherRevealTimer);
            state.launcherRevealTimer = null;
        }
    }

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function launcherMode() {
        return state.config?.launcher?.mode || 'circle';
    }

    function cardConfig() {
        return state.config?.launcher?.card || {};
    }

    function cardSnoozeDelayMs() {
        const configured = Number(cardConfig().dismiss_reshow_seconds);
        if (Number.isFinite(configured) && configured >= 3) {
            return Math.min(10, configured) * 1000;
        }

        return 4000;
    }

    function clearLegacyCardDismissStorage() {
        try {
            localStorage.removeItem(`ac_widget_card_dismiss_${widgetKey}`);
        } catch {
            // Ignore storage failures.
        }
    }

    function restoreCardCollapsedPreference() {
        try {
            state.cardCollapsed = sessionStorage.getItem(`ac_widget_card_collapsed_${widgetKey}`) === '1';
        } catch {
            state.cardCollapsed = false;
        }
    }

    function persistCardCollapsed(collapsed) {
        try {
            if (collapsed) {
                sessionStorage.setItem(`ac_widget_card_collapsed_${widgetKey}`, '1');
            } else {
                sessionStorage.removeItem(`ac_widget_card_collapsed_${widgetKey}`);
            }
        } catch {
            // Ignore storage failures.
        }
    }

    function applyCardCompactState() {
        const card = document.getElementById('ac-widget-card');
        if (!card) {
            return;
        }

        card.classList.toggle('ac-compact', state.cardCollapsed);
        card.setAttribute(
            'aria-label',
            state.cardCollapsed ? 'Counsellor quick start' : 'Counsellor invitation',
        );
    }

    function prefersReducedMotion() {
        return window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches === true;
    }

    function shouldSuppressCardLauncher() {
        return state.open
            || launcherMode() !== 'card';
    }

    function clearCardReshowTimer() {
        if (state.cardReshowTimer) {
            clearTimeout(state.cardReshowTimer);
            state.cardReshowTimer = null;
        }
    }

    function hideCardLauncher() {
        const card = document.getElementById('ac-widget-card');
        if (card) {
            card.classList.remove('visible');
        }
        state.cardVisible = false;
        if (state.cardTimer) {
            clearTimeout(state.cardTimer);
            state.cardTimer = null;
        }
    }

    function collapseCardLauncher() {
        state.cardCollapsed = true;
        persistCardCollapsed(true);

        clearCardReshowTimer();

        if (state.cardTimer) {
            clearTimeout(state.cardTimer);
            state.cardTimer = null;
        }

        applyCardCompactState();
    }

    function dismissCardLauncher() {
        collapseCardLauncher();
        hideCardLauncher();

        if (launcherMode() !== 'card') {
            return;
        }

        state.cardReshowTimer = setTimeout(() => {
            state.cardReshowTimer = null;
            showCardLauncher();
        }, cardSnoozeDelayMs());
    }

    function applyCardLauncherContent() {
        const card = document.getElementById('ac-widget-card');
        const image = document.getElementById('ac-widget-card-image');
        const fallback = document.getElementById('ac-widget-card-image-fallback');
        const title = document.getElementById('ac-widget-card-title');
        const subtitle = document.getElementById('ac-widget-card-subtitle');
        const trust = document.getElementById('ac-widget-card-trust');
        const cta = document.getElementById('ac-widget-card-cta');
        const config = cardConfig();

        if (!card || !title || !subtitle || !trust || !cta || !image || !fallback) {
            return;
        }

        title.textContent = config.title || 'Need help?';
        subtitle.textContent = config.subtitle || 'Ask our AI counsellor anything.';
        trust.textContent = config.trust_text || '';
        cta.textContent = config.cta_text || 'Start chat';

        const candidates = [];
        if (typeof config.image_url === 'string' && config.image_url.trim() !== '') {
            candidates.push(config.image_url.trim());
        }
        if (state.config?.branding?.logo_url) {
            candidates.push(state.config.branding.logo_url);
        }
        if (typeof state.config?.launcher?.logo_url === 'string' && state.config.launcher.logo_url.trim() !== '') {
            candidates.push(state.config.launcher.logo_url.trim());
        }

        fallback.textContent = assistantInitials() || 'AI';
        let index = 0;
        const showFallback = () => {
            image.onload = null;
            image.onerror = null;
            image.removeAttribute('src');
            image.style.display = 'none';
            fallback.style.display = 'flex';
        };
        const tryNext = () => {
            if (index >= candidates.length) {
                showFallback();

                return;
            }
            const url = candidates[index];
            index += 1;
            image.onload = () => {
                image.style.display = 'block';
                fallback.style.display = 'none';
            };
            image.onerror = () => tryNext();
            image.src = url;
            image.alt = `${assistantLabel()} counsellor`;
        };

        if (candidates.length === 0) {
            showFallback();
        } else {
            tryNext();
        }

        card.classList.remove('ac-animate-slide-up', 'ac-animate-bounce-once');
        cta.classList.remove('ac-animate-pulse');
        if (!state.cardCollapsed && !prefersReducedMotion()) {
            const animation = config.animation || 'soft_slide_up';
            if (animation === 'soft_slide_up' || animation === 'gentle_pulse') {
                card.classList.add('ac-animate-slide-up');
            }
            if (animation === 'soft_bounce_once') {
                card.classList.add('ac-animate-bounce-once');
            }
            if (animation === 'gentle_pulse' || animation === 'soft_slide_up') {
                cta.classList.add('ac-animate-pulse');
            }
        }

        if (state.config?.branding?.widget_position === 'bottom_left') {
            card.classList.add('ac-position-left');
        } else {
            card.classList.remove('ac-position-left');
        }

        applyCardCompactState();
    }

    function showCardLauncher() {
        if (shouldSuppressCardLauncher()) {
            return;
        }

        if (state.cardTimer) {
            clearTimeout(state.cardTimer);
            state.cardTimer = null;
        }

        const card = document.getElementById('ac-widget-card');
        if (!card) {
            return;
        }

        applyCardLauncherContent();
        applyCardCompactState();
        card.classList.add('visible');
        state.cardVisible = true;
    }

    function scheduleCardLauncher() {
        if (state.cardTimer) {
            clearTimeout(state.cardTimer);
            state.cardTimer = null;
        }

        if (state.cardReshowTimer) {
            return;
        }

        if (shouldSuppressCardLauncher()) {
            hideCardLauncher();

            return;
        }

        if (state.cardCollapsed) {
            showCardLauncher();

            return;
        }

        const delayMs = Math.max(0, Number(cardConfig().delay_seconds ?? 5)) * 1000;
        state.cardTimer = setTimeout(showCardLauncher, delayMs);
    }

    function applyLauncherVisibility() {
        const mode = launcherMode();
        const toggle = document.getElementById('ac-widget-toggle');
        const teaser = document.getElementById('ac-widget-teaser');
        const card = document.getElementById('ac-widget-card');

        if (toggle) {
            toggle.style.display = mode === 'circle' ? '' : 'none';
        }
        if (teaser) {
            teaser.style.display = mode === 'circle' ? '' : 'none';
        }
        if (card) {
            card.style.display = mode === 'card' ? '' : 'none';
        }

        if (mode === 'disabled') {
            clearLauncherRevealTimer();
            clearCardReshowTimer();
            if (toggle) {
                toggle.style.display = 'none';
            }
            if (teaser) {
                teaser.style.display = 'none';
            }
            hideCardLauncher();
            if (card) {
                card.style.display = 'none';
            }

            return;
        }

        if (mode === 'circle') {
            clearLauncherRevealTimer();
            clearCardReshowTimer();
            hideCardLauncher();
            state.launcherRevealTimer = setTimeout(() => {
                state.launcherRevealTimer = null;
                if (!state.open && !state.teaserDismissed && launcherMode() === 'circle') {
                    showTeaser(7000);
                }
            }, 1200);
        } else if (mode === 'card') {
            clearLauncherRevealTimer();
            hideTeaser();
            applyCardLauncherContent();
            if (state.cardVisible) {
                showCardLauncher();
            } else {
                scheduleCardLauncher();
            }
        }
    }

    async function openWidgetPanel() {
        const panel = document.getElementById('ac-widget-panel');
        if (!panel || state.open) {
            return;
        }

        state.open = true;
        state.teaserDismissed = true;
        clearLauncherRevealTimer();
        clearCardReshowTimer();
        hideTeaser();
        hideCardLauncher();
        dismissReplyNotification();
        panel.classList.add('open');

        const ready = await ensureSession();
        if (ready) {
            setSendingState(false);
            scrollToBottom(true);
        }
    }

    function applyBranding(config) {
        const branding = config?.branding || {};
        const title = document.getElementById('ac-widget-title');
        const avatar = document.getElementById('ac-widget-avatar');
        const avatarImage = document.getElementById('ac-widget-avatar-image');
        const avatarFallback = document.getElementById('ac-widget-avatar-fallback');
        const toggle = document.getElementById('ac-widget-toggle');
        const root = document.getElementById('ac-widget-root');
        const panel = document.getElementById('ac-widget-panel');
        const poweredBy = document.getElementById('ac-widget-powered-by');
        const poweredByLabel = document.getElementById('ac-widget-powered-by-label');
        const poweredByLogo = document.getElementById('ac-widget-powered-by-logo');

        if (title) {
            title.textContent = assistantLabel();
        }
        if (avatar && avatarImage && avatarFallback) {
            const logoUrl = branding.logo_url || null;
            avatarFallback.textContent = assistantInitials();
            if (logoUrl) {
                avatarImage.src = logoUrl;
                avatarImage.alt = `${assistantLabel()} logo`;
                avatarImage.style.display = 'block';
                avatarFallback.style.display = 'none';
            } else {
                avatarImage.removeAttribute('src');
                avatarImage.style.display = 'none';
                avatarFallback.style.display = 'inline-flex';
            }
        }
        if (toggle) {
            toggle.setAttribute('aria-label', `Open chat with ${assistantLabel()}`);
        }
        applyLauncher();
        applyTeaserText();
        applyLauncherVisibility();
        if (root && branding.widget_position === 'bottom_left') {
            root.style.left = '20px';
            root.style.right = 'auto';
            root.classList.add('ac-position-left');
        } else if (root) {
            root.classList.remove('ac-position-left');
        }
        if (panel) {
            panel.classList.toggle('expanded', state.expanded);
        }
        if (poweredBy && poweredByLabel && poweredByLogo) {
            const powered = state.config?.powered_by || {};
            const showPoweredBy = powered.enabled === true && typeof powered.label === 'string' && powered.label.trim() !== '';
            poweredBy.classList.toggle('visible', showPoweredBy);
            poweredByLabel.textContent = showPoweredBy ? powered.label.trim() : '';

            if (showPoweredBy && typeof powered.logo_url === 'string' && powered.logo_url !== '') {
                poweredByLogo.src = powered.logo_url;
                poweredByLogo.alt = 'Platform';
                poweredByLogo.style.display = 'inline-block';
            } else {
                poweredByLogo.removeAttribute('src');
                poweredByLogo.style.display = 'none';
            }
        }
        updateHandoffUi();
    }

    function messagesContainer() {
        return document.getElementById('ac-widget-messages');
    }

    function isNearBottom(container, threshold = 72) {
        return container.scrollHeight - container.scrollTop - container.clientHeight < threshold;
    }

    function scrollToBottom(force = false) {
        const container = messagesContainer();
        if (!container) {
            return;
        }

        if (force || state.stickToBottom || isNearBottom(container)) {
            requestAnimationFrame(() => {
                container.scrollTop = container.scrollHeight;
            });
            state.stickToBottom = true;
        }
    }

    function renderTypingIndicator() {
        const container = messagesContainer();
        if (!container || !state.typing) {
            return;
        }

        let el = document.getElementById('ac-typing-indicator');
        if (!el) {
            el = document.createElement('div');
            el.id = 'ac-typing-indicator';
            el.className = 'ac-typing';
            el.innerHTML = `<span>${assistantLabel()} is typing</span><span class="ac-typing-dots" aria-hidden="true"><span></span><span></span><span></span></span>`;
            container.appendChild(el);
        }
        scrollToBottom(true);
    }

    function removeTypingIndicator() {
        document.getElementById('ac-typing-indicator')?.remove();
    }

    function escapeHtml(text) {
        return String(text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function linkLabelFromUrl(url) {
        try {
            const parsed = new URL(url);
            const path = parsed.pathname.toLowerCase();
            const fileName = path.split('/').pop() || '';

            if (path.includes('shop') || path.includes('store') || /handbook|book/i.test(path)) {
                return 'Buy / view book';
            }

            if (path.includes('enquiry')) {
                return 'Open enquiry form';
            }

            if (path.includes('students') || path.includes('register')) {
                return 'Register online (₹199)';
            }

            if (/\.pdf$/i.test(path)) {
                if (/brochure/i.test(path) || /brochure/i.test(fileName)) {
                    return 'Download brochure';
                }

                const baseName = fileName.replace(/\.pdf$/i, '').replace(/[-_]+/g, ' ').trim();

                return baseName ? `Download ${baseName}` : 'Download PDF';
            }

            if (/\.(doc|docx|zip|xlsx?|pptx?)$/i.test(path)) {
                return 'Download file';
            }

            if (/brochure|download/i.test(path)) {
                return 'Download brochure';
            }

            return 'Open link';
        } catch {
            return 'Open link';
        }
    }

    function linkKindFromUrl(url) {
        try {
            const path = new URL(url).pathname.toLowerCase();

            if (/\.(pdf|doc|docx|zip|xlsx?|pptx?)$/i.test(path) || /brochure|download/i.test(path)) {
                return 'download';
            }

            if (/enquiry|students|register|apply|admission/i.test(path)) {
                return 'form';
            }

            return 'external';
        } catch {
            return 'external';
        }
    }

    function linkIconForKind(kind) {
        if (kind === 'download') {
            return '↓';
        }

        if (kind === 'form') {
            return '↗';
        }

        return '↗';
    }

    function buildMessageLink(url, customLabel) {
        const safeUrl = String(url).replace(/"/g, '&quot;');
        const label = escapeHtml(String(customLabel || linkLabelFromUrl(url)).trim());
        const kind = linkKindFromUrl(url);
        const icon = linkIconForKind(kind);

        return `<a href="${safeUrl}" target="_blank" rel="noopener noreferrer" class="ac-msg-link ac-msg-link-${kind}"><span class="ac-msg-link-icon" aria-hidden="true">${icon}</span><span class="ac-msg-link-text">${label}</span></a>`;
    }

    function enrichInlineText(text) {
        let html = escapeHtml(text);

        html = html.replace(/\[([^\]]+)\]\((https?:\/\/[^\s<>"')]+)\)/gi, (_, label, url) => {
            const trimmed = url.replace(/[.,;:!?)]+$/g, '');

            return buildMessageLink(trimmed, label.trim());
        });

        html = html.replace(/(\bhttps?:\/\/[^\s<>"']+)/gi, (match, _group, offset, full) => {
            const before = full.slice(Math.max(0, offset - 7), offset);

            if (before.includes('href="') || before.includes("href='")) {
                return match;
            }

            const trimmed = match.replace(/[.,;:!?)]+$/g, '');
            const trailing = match.slice(trimmed.length);

            return `${buildMessageLink(trimmed)}${escapeHtml(trailing)}`;
        });

        html = html.replace(
            /\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/gi,
            (email) => `<a href="mailto:${encodeURIComponent(email)}" class="ac-msg-email">${email}</a>`,
        );

        html = html.replace(
            /\b(INR\s?[\d,]+(?:\.\d+)?|₹\s?[\d,]+(?:\.\d+)?)\b/gi,
            '<span class="ac-msg-highlight">$1</span>',
        );

        html = html.replace(
            /(\+91[\s-]?[6-9]\d{9}|\+91[\s-]?\d{10}|\b[6-9]\d{9}\b)/g,
            (match) => {
                const digits = match.replace(/\D/g, '');
                const normalized = digits.length === 10 ? `+91${digits}` : `+${digits}`;

                return `<a href="tel:${normalized}" class="ac-msg-tel">${match}</a>`;
            },
        );

        return html;
    }

    function messageHasAction(text) {
        return /https?:\/\//i.test(text)
            || /\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i.test(text)
            || /(\+91[\s-]?[6-9]\d{9}|\+91[\s-]?\d{10}|\b[6-9]\d{9}\b)/.test(text);
    }

    function parseAssistantMessage(text) {
        const rawLines = String(text).split(/\n/).map((line) => line.trim()).filter(Boolean);
        const bullets = [];
        const opening = [];
        let followUp = null;
        const lines = [...rawLines];

        if (lines.length > 1 && /\?\s*$/.test(lines[lines.length - 1]) && !/^•\s/.test(lines[lines.length - 1]) && !/^[-*]\s/.test(lines[lines.length - 1])) {
            followUp = lines.pop();
        }

        lines.forEach((line) => {
            if (/^•\s+/.test(line) || /^[-*]\s+/.test(line)) {
                bullets.push(line.replace(/^•\s+/, '').replace(/^[-*]\s+/, ''));
            } else {
                opening.push(line);
            }
        });

        return {
            opening: opening.join(' '),
            bullets,
            followUp,
        };
    }

    function formatMessageHtml(body, roleClass) {
        if (roleClass === 'visitor') {
            return `<div class="ac-msg-rich"><p class="ac-msg-lead">${enrichInlineText(body)}</p></div>`;
        }

        const parsed = parseAssistantMessage(body);
        const hasStructure = parsed.opening || parsed.bullets.length > 0 || parsed.followUp;

        if (!hasStructure) {
            return `<div class="ac-msg-rich"><p class="ac-msg-lead">${enrichInlineText(body)}</p></div>`;
        }

        let html = '<div class="ac-msg-rich">';

        if (parsed.opening) {
            html += `<p class="ac-msg-lead">${enrichInlineText(parsed.opening)}</p>`;
        }

        if (parsed.bullets.length > 0) {
            html += '<ul class="ac-msg-list">';
            parsed.bullets.forEach((bullet) => {
                const actionClass = messageHasAction(bullet) ? ' class="ac-msg-action-item"' : '';
                html += `<li${actionClass}><div class="ac-msg-list-content">${enrichInlineText(bullet)}</div></li>`;
            });
            html += '</ul>';
        }

        if (parsed.followUp) {
            html += `<p class="ac-msg-followup">${enrichInlineText(parsed.followUp)}</p>`;
        }

        html += '</div>';

        return html;
    }

    function setMessageContent(element, prefix, body, roleClass) {
        element.textContent = '';

        if (prefix) {
            element.appendChild(document.createTextNode(prefix));
        }

        const content = document.createElement('div');
        content.className = 'ac-msg-content';
        content.innerHTML = formatMessageHtml(body, roleClass);
        element.appendChild(content);
    }

    function renderMessages() {
        const container = messagesContainer();
        if (!container) {
            return;
        }

        container.textContent = '';
        state.messages.forEach((message) => {
            const div = document.createElement('div');
            let roleClass = 'system';
            if (message.role === 'visitor') {
                roleClass = 'visitor';
            } else if (message.role === 'counsellor') {
                roleClass = 'counsellor';
            } else if (message.role === 'assistant') {
                roleClass = 'assistant';
            }

            if (message.type === 'session-divider') {
                div.className = 'ac-msg session-divider';
                div.textContent = message.body;
            } else {
                div.className = `ac-msg ${roleClass}${message.archived ? ' archived' : ''}`;
                const prefix = message.sender_name ? `${message.sender_name}: ` : '';
                setMessageContent(div, prefix, message.body, roleClass);
            }

            container.appendChild(div);
            state.lastMessageUuid = message.uuid || state.lastMessageUuid;
        });

        if (state.typing) {
            renderTypingIndicator();
        }

        scrollToBottom();
    }

    function shouldShowProminentHandoff() {
        if (!state.config?.human_transfer?.enabled) {
            return false;
        }

        return Boolean(state.handoffProminent);
    }

    function updateLocationChip() {
        const chip = document.getElementById('ac-widget-location-chip');
        if (!chip) {
            return;
        }

        const show = state.showLocationChip
            && !state.locationChipDismissed
            && !state.humanMode
            && !state.handoffRequested
            && !state.sessionExpired;

        chip.style.display = show ? 'block' : 'none';
    }

    function syncHumanState() {
        const counsellorMessages = state.messages.filter((m) => m.role === 'counsellor');
        const hasCounsellorMessage = counsellorMessages.length > 0;

        state.humanMode = HUMAN_MODES.includes(state.mode) || hasCounsellorMessage;
        state.humanJoined = state.humanMode;
        state.handoffRequested = ! state.humanMode
            && (state.mode === 'handoff_requested' || state.handoffRequestInFlight || state.handoffRequestUuid !== null);

        if (hasCounsellorMessage) {
            const last = counsellorMessages[counsellorMessages.length - 1];
            if (last.sender_name && last.sender_name.trim() !== '') {
                state.activeCounsellorName = last.sender_name.trim();
            }
        }
    }

    function updateDisclosure() {
        const el = document.getElementById('ac-widget-disclosure');
        if (!el) {
            return;
        }

        if (state.humanMode) {
            el.textContent = HUMAN_DISCLOSURE_MESSAGE;
            el.style.display = '';

            return;
        }

        // AI-first mode: keep disclosure in welcome/footer only, not a repeated status line.
        el.textContent = '';
        el.style.display = 'none';
    }

    function updateStatusbarVisibility() {
        const bar = document.getElementById('ac-widget-statusbar');
        const disclosure = document.getElementById('ac-widget-disclosure');
        const subtle = document.getElementById('ac-widget-handoff-subtle');

        if (!bar) {
            return;
        }

        const showDisclosure = disclosure
            && disclosure.style.display !== 'none'
            && (disclosure.textContent || '').trim() !== '';
        const showSubtle = subtle && subtle.style.display !== 'none';

        bar.classList.toggle('visible', Boolean(showDisclosure || showSubtle));
    }

    function updateHandoffUi() {
        syncHumanState();

        const subtle = document.getElementById('ac-widget-handoff-subtle');
        const prominent = document.getElementById('ac-human-transfer');
        const status = document.getElementById('ac-widget-handoff-status');
        const transfer = state.config?.human_transfer;

        const hideCtas = () => {
            if (subtle) subtle.style.display = 'none';
            if (prominent) prominent.classList.remove('prominent');
        };

        if (status) {
            status.style.display = 'none';
            status.classList.remove('joined', 'waiting');
            status.textContent = '';
        }

        updateDisclosure();
        updateLocationChip();

        // Counsellor has joined or a human/counsellor message exists: suppress every CTA.
        if (state.humanMode) {
            hideCtas();
            if (status) {
                const name = state.activeCounsellorName && state.activeCounsellorName.trim() !== ''
                    ? state.activeCounsellorName.trim()
                    : 'a counsellor';
                status.textContent = `You are chatting with ${name}`;
                status.classList.add('joined');
                status.style.display = 'block';
            }

            updateStatusbarVisibility();

            return;
        }

        // Human requested but not yet joined: show a non-clickable waiting status only.
        if (state.handoffRequested) {
            hideCtas();
            if (status) {
                status.textContent = 'Waiting for counsellor…';
                status.classList.add('waiting');
                status.style.display = 'block';
            }

            updateStatusbarVisibility();

            return;
        }

        if (!subtle || !prominent || !transfer?.enabled || state.sessionExpired) {
            hideCtas();
            updateStatusbarVisibility();

            return;
        }

        if (shouldShowProminentHandoff()) {
            subtle.style.display = 'none';
            prominent.classList.add('prominent');
            prominent.textContent = transfer.label || 'Talk to counsellor';
        } else {
            prominent.classList.remove('prominent');
            subtle.style.display = 'none';
        }

        updateStatusbarVisibility();
    }

    function detectHandoffIntent(text) {
        return HANDOFF_INTENT_PATTERNS.some((pattern) => pattern.test(text));
    }

    function detectAiFallback(reply) {
        if (!reply) {
            return true;
        }

        if (reply.role === 'system') {
            const body = (reply.body || '').toLowerCase();
            return FALLBACK_REPLY_MARKERS.some((marker) => body.includes(marker));
        }

        return false;
    }

    function maybeOfferHumanHandoff() {
        const offer = state.config?.human_transfer?.offer_message;
        if (!offer || offer.trim() === '' || state.handoffOfferShown || !state.config?.human_transfer?.enabled) {
            return;
        }

        if (state.humanMode || state.handoffRequested) {
            return;
        }

        state.handoffOfferShown = true;
        state.messages.push({ role: 'system', body: offer });
        state.handoffProminent = true;
        updateHandoffUi();
        renderMessages();
    }

    function isSessionAuthError(message) {
        const text = (message || '').toLowerCase();
        return text.includes('invalid or expired session') || text.includes('session token required');
    }

    async function api(path, options = {}) {
        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            ...(options.headers || {}),
        };

        if (state.token) {
            headers.Authorization = `Bearer ${state.token}`;
        }

        const response = await fetch(`${gatewayBase}${path}`, {
            ...options,
            headers,
        });

        const data = await response.json().catch(() => ({}));

        if (!response.ok) {
            if (response.status === 401 && path !== '/session') {
                state.token = null;
                state.expiresAt = null;
                clearPersistedSession();
            }

            const error = new Error(data.message || 'Request failed');
            error.status = response.status;
            throw error;
        }

        return data;
    }

    function showDisclosure() {
        updateDisclosure();
    }

    function showError(message) {
        const el = document.getElementById('ac-widget-error');
        if (el) {
            el.textContent = message || '';
            el.classList.toggle('ac-status-success', false);
        }
    }

    function showStatus(message, { success = false } = {}) {
        const el = document.getElementById('ac-widget-error');
        if (el) {
            el.textContent = message || '';
            el.classList.toggle('ac-status-success', Boolean(success && message));
        }
    }

    function appendSystemNotice(body) {
        state.messages.push({ role: 'system', body });
        renderMessages();
    }

    function isIncomingReplyRole(role) {
        return role === 'assistant' || role === 'system' || role === 'counsellor';
    }

    function shouldNotifyForReply() {
        return document.hidden || !state.open;
    }

    function truncatePreview(text, max = 140) {
        const clean = String(text || '').replace(/\s+/g, ' ').trim();
        if (clean.length <= max) {
            return clean;
        }

        return `${clean.slice(0, max - 1)}…`;
    }

    async function ensureNotificationPermission() {
        if (typeof Notification === 'undefined' || Notification.permission !== 'default') {
            return Notification?.permission || 'denied';
        }

        try {
            return await Notification.requestPermission();
        } catch {
            return 'denied';
        }
    }

    function playReplySound() {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) {
                return;
            }

            if (!state.audioContext) {
                state.audioContext = new Ctx();
            }

            const ctx = state.audioContext;
            if (ctx.state === 'suspended') {
                ctx.resume().catch(() => {});
            }

            const start = ctx.currentTime;
            [523.25, 659.25].forEach((frequency, index) => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                const at = start + (index * 0.13);

                osc.type = 'sine';
                osc.frequency.value = frequency;
                gain.gain.setValueAtTime(0.0001, at);
                gain.gain.exponentialRampToValueAtTime(0.07, at + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.0001, at + 0.2);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(at);
                osc.stop(at + 0.22);
            });
        } catch {
            // Ignore audio failures (autoplay restrictions, unsupported browsers).
        }
    }

    function flashDocumentTitle() {
        if (!document.hidden) {
            return;
        }

        const original = state.originalDocumentTitle || document.title;
        let showAlert = false;

        if (state.titleFlashTimer) {
            clearInterval(state.titleFlashTimer);
        }

        state.titleFlashTimer = setInterval(() => {
            document.title = showAlert ? `New reply — ${original}` : original;
            showAlert = !showAlert;
        }, 1100);
    }

    function restoreDocumentTitle() {
        if (state.titleFlashTimer) {
            clearInterval(state.titleFlashTimer);
            state.titleFlashTimer = null;
        }

        if (state.originalDocumentTitle) {
            document.title = state.originalDocumentTitle;
        }
    }

    function updateUnreadBadge() {
        const badge = document.getElementById('ac-widget-toggle-badge');
        if (!badge) {
            return;
        }

        badge.classList.toggle('ac-unread', state.unreadReplyCount > 0 && !state.open);
    }

    function dismissReplyNotification() {
        state.unreadReplyCount = 0;
        updateUnreadBadge();

        const toast = document.getElementById('ac-widget-reply-toast');
        if (toast) {
            toast.classList.remove('visible');
        }

        if (state.replyToastTimer) {
            clearTimeout(state.replyToastTimer);
            state.replyToastTimer = null;
        }

        restoreDocumentTitle();
    }

    function showReplyToast(preview) {
        const toast = document.getElementById('ac-widget-reply-toast');
        const body = document.getElementById('ac-widget-reply-toast-body');
        if (!toast || !body) {
            return;
        }

        body.textContent = preview;
        toast.classList.add('visible');

        if (state.replyToastTimer) {
            clearTimeout(state.replyToastTimer);
        }

        state.replyToastTimer = setTimeout(() => {
            toast.classList.remove('visible');
        }, 12000);
    }

    function showBrowserNotification(preview) {
        if (typeof Notification === 'undefined' || Notification.permission !== 'granted') {
            return;
        }

        try {
            const notification = new Notification(`${assistantLabel()} replied`, {
                body: preview,
                tag: `ac-widget-reply-${widgetKey}`,
                renotify: true,
            });

            notification.onclick = () => {
                window.focus();
                openWidgetPanel();
                dismissReplyNotification();
                notification.close();
            };
        } catch {
            // Ignore notification failures.
        }
    }

    function notifyIncomingReply(message) {
        if (!message || !isIncomingReplyRole(message.role || 'system')) {
            return;
        }

        if (!shouldNotifyForReply()) {
            return;
        }

        const preview = truncatePreview(message.body);
        state.unreadReplyCount += 1;
        updateUnreadBadge();
        playReplySound();
        flashDocumentTitle();
        showReplyToast(preview);
        showBrowserNotification(preview);
    }

    function showSessionRecovery() {
        state.sessionExpired = true;
        state.messages = state.messages.map((message) => ({ ...message, archived: true }));
        state.archivedSession = true;
        state.token = null;
        state.expiresAt = null;
        clearPersistedSession();
        removeTypingIndicator();
        state.typing = false;
        setSendingState(false);

        const recovery = document.getElementById('ac-widget-recovery');
        if (recovery) {
            recovery.style.display = 'block';
        }

        showError('');
        updateHandoffUi();
        renderMessages();
    }

    async function startSession({ preserveMessages = false } = {}) {
        state.loading = true;
        showError('');

        try {
            const data = await api('/session', {
                method: 'POST',
                body: JSON.stringify({
                    widget_key: widgetKey,
                    source_url: window.location.href,
                    locale: navigator.language || 'en',
                }),
            });

            state.token = data.session_token;
            state.expiresAt = data.expires_at || null;
            persistSession(state.token, state.expiresAt);
            state.config = data.configuration || null;
            state.sessionExpired = false;
            state.visitorMessageCount = 0;
            state.handoffProminent = false;
            state.handoffOfferShown = false;
            state.showLocationChip = false;
            state.locationChipDismissed = false;
            state.mode = 'ai';
            state.handoffRequested = false;
            state.humanMode = false;
            state.humanJoined = false;
            state.activeCounsellorName = null;
            state.handoffRequestUuid = null;
            state.handoffRequestInFlight = false;

            const recovery = document.getElementById('ac-widget-recovery');
            if (recovery) {
                recovery.style.display = 'none';
            }

            if (state.config) {
                injectStyles(state.config);
                applyBranding(state.config);
                showDisclosure(state.config);
            }

            if (!preserveMessages) {
                const welcome = data.welcome_message || state.config?.messages?.welcome;
                state.messages = welcome ? [{ role: 'system', body: welcome }] : [];
            } else if (state.archivedSession) {
                state.messages.push({ role: 'system', body: '— New conversation —', type: 'session-divider' });
                state.archivedSession = false;
            }

            renderMessages();
            updateHandoffUi();
        } catch (error) {
            showError(error.message);
        } finally {
            state.loading = false;
        }
    }

    async function startNewChat() {
        await startSession({ preserveMessages: true });
    }

    async function ensureSession() {
        if (state.token) {
            return true;
        }

        const restored = restorePersistedSession();
        if (restored) {
            state.token = restored.token;
            state.expiresAt = restored.expiresAt;

            try {
                const data = await api('/config');
                state.config = data.configuration || state.config;
                state.mode = data.mode || state.mode;
                state.handoffRequested = Boolean(data.handoff_requested)
                    || state.mode === 'handoff_requested'
                    || state.mode === 'human';
                state.handoffProminent = Boolean(data.handoff_eligible) || state.handoffRequested;
                if (Array.isArray(data.messages) && data.messages.length > 0) {
                    state.messages = data.messages;
                    state.visitorMessageCount = data.messages.filter((m) => m.role === 'visitor').length;
                }
                if (state.config) {
                    injectStyles(state.config);
                    applyBranding(state.config);
                    showDisclosure(state.config);
                }
                updateHandoffUi();
                renderMessages();
                return true;
            } catch (error) {
                if (error.status === 401) {
                    showSessionRecovery();
                    return false;
                }
            }
        }

        await startSession();
        return Boolean(state.token);
    }

    function setSendingState(active) {
        state.sending = active;
        const sendBtn = document.getElementById('ac-widget-send');
        const input = document.getElementById('ac-widget-input');
        if (sendBtn) {
            sendBtn.disabled = active || state.sessionExpired || !state.token;
        }
        if (input) {
            input.disabled = state.sessionExpired || !state.token;
        }
    }

    async function requestHandoff() {
        // Prevent duplicate handoff requests once one is in flight, requested, or a human is active.
        if (state.handoffRequestInFlight || state.handoffRequested || state.humanMode) {
            return;
        }

        state.handoffRequestInFlight = true;
        // Reflect "waiting" status immediately so the CTA cannot be triggered again.
        updateHandoffUi();

        try {
            state.handoffRequestUuid = window.crypto?.randomUUID ? window.crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`;
            const data = await api('/handoff', {
                method: 'POST',
                body: JSON.stringify({ handoff_request_uuid: state.handoffRequestUuid }),
            });
            state.mode = data.mode || 'handoff_requested';
            if (data.acknowledgement) {
                state.messages.push({
                    uuid: data.acknowledgement.uuid,
                    role: data.acknowledgement.role || 'system',
                    body: data.acknowledgement.body,
                });
                renderMessages();
            }
            updateHandoffUi();
            startPolling();
        } finally {
            state.handoffRequestInFlight = false;
            updateHandoffUi();
        }
    }

    function startPolling() {
        if (state.pollTimer) {
            return;
        }

        state.pollTimer = setInterval(async () => {
            if (!state.token) {
                return;
            }

            const waitingForHuman = state.mode === 'handoff_requested' || state.mode === 'human';
            if (!state.open && !waitingForHuman) {
                return;
            }

            try {
                const query = state.lastMessageUuid ? `?after=${encodeURIComponent(state.lastMessageUuid)}` : '';
                const data = await api(`/messages/poll${query}`);
                state.mode = data.mode || state.mode;
                (data.messages || []).forEach((message) => {
                    if (!state.messages.find((m) => m.uuid === message.uuid)) {
                        state.messages.push(message);
                        notifyIncomingReply(message);
                    }
                });
                renderMessages();
                updateHandoffUi();
            } catch (error) {
                if (error.status === 401) {
                    showSessionRecovery();
                }
            }
        }, 5000);
    }

    async function sendMessage(body) {
        if (state.sending || state.sessionExpired || !state.token) {
            return;
        }

        state.sending = true;
        state.typing = true;
        setSendingState(true);
        showError('');
        renderMessages();

        try {
            await ensureNotificationPermission();
            const requestId = window.crypto?.randomUUID ? window.crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`;
            const data = await api('/messages', {
                method: 'POST',
                body: JSON.stringify({ body, request_id: requestId }),
            });

            if (data.session_expires_at) {
                state.expiresAt = data.session_expires_at;
                persistSession(state.token, state.expiresAt);
            }

            state.messages.push(
                { uuid: data.visitor_message.uuid, role: 'visitor', body: data.visitor_message.body },
            );
            state.visitorMessageCount += 1;
            hideCardLauncher();

            if (typeof data.handoff_prominent === 'boolean') {
                state.handoffProminent = data.handoff_prominent;
            }
            if (typeof data.handoff_requested === 'boolean') {
                state.handoffRequested = data.handoff_requested;
            } else if (data.mode === 'handoff_requested' || data.mode === 'human') {
                state.handoffRequested = true;
            }
            if (typeof data.handoff_eligible === 'boolean' && data.handoff_eligible && !state.handoffRequested) {
                state.handoffProminent = true;
            }

            if (detectHandoffIntent(body)) {
                state.handoffProminent = true;
            }

            if (typeof data.show_location_chip === 'boolean') {
                state.showLocationChip = data.show_location_chip;
            }

            if (data.reply) {
                const replyMessage = {
                    uuid: data.reply.uuid,
                    role: data.reply.role || 'system',
                    body: data.reply.body,
                    sender_name: data.reply.sender_name,
                };
                state.messages.push(replyMessage);
                notifyIncomingReply(replyMessage);
            }

            state.mode = data.mode || state.mode;
            if (state.mode === 'handoff_requested' || state.mode === 'human') {
                startPolling();
            }

            maybeOfferHumanHandoff();
            updateHandoffUi();
            updateLocationChip();
            renderMessages();
        } catch (error) {
            if (error.status === 401 || isSessionAuthError(error.message)) {
                showSessionRecovery();
            } else {
                showError('We could not send your message. Please try again.');
            }
        } finally {
            state.typing = false;
            removeTypingIndicator();
            state.sending = false;
            setSendingState(false);
            renderMessages();
        }
    }

    async function submitOffline(formData) {
        await api('/offline', {
            method: 'POST',
            body: JSON.stringify(formData),
        });
        state.messages.push({ role: 'system', body: 'Thanks — we received your message and will follow up.' });
        renderMessages();
    }

    async function useBrowserLocation() {
        const chip = document.getElementById('ac-widget-location-chip');

        if (!navigator.geolocation) {
            showError('Location is not available in this browser. Please type your city and state in chat.');
            state.locationChipDismissed = true;
            updateLocationChip();

            return;
        }

        if (chip) {
            chip.disabled = true;
            chip.textContent = 'Getting location…';
        }

        showStatus('Requesting your location…');

        navigator.geolocation.getCurrentPosition(
            async (position) => {
                try {
                    showStatus('Saving your location…');

                    const data = await api('/location', {
                        method: 'POST',
                        body: JSON.stringify({
                            city: 'Nearby area',
                            state: null,
                            consent: true,
                            latitude: position.coords.latitude,
                            longitude: position.coords.longitude,
                        }),
                    });

                    state.showLocationChip = data.show_location_chip === true ? true : false;
                    state.locationChipDismissed = true;
                    updateLocationChip();

                    if (data.reply && data.reply.body) {
                        state.messages.push({
                            role: 'assistant',
                            body: data.reply.body,
                            uuid: data.reply.uuid || null,
                            created_at: data.reply.created_at || null,
                            sender_name: data.reply.sender_name || null,
                        });
                        renderMessages();
                        showStatus('Location saved.', { success: true });
                    } else {
                        const label = (data.city_state || [data.city, data.state].filter(Boolean).join(', ')).trim();
                        const notice = label
                            ? `Thanks — location saved (${label}).`
                            : 'Thanks — location saved.';

                        appendSystemNotice(notice);
                        showStatus(notice, { success: true });
                    }
                } catch (error) {
                    showError('Could not save location. Please type your city and state in chat.');
                    if (chip) {
                        chip.disabled = false;
                        chip.textContent = 'Use my location';
                    }
                }
            },
            () => {
                showError('Location permission denied. Please type your city and state in chat.');
                state.locationChipDismissed = true;
                updateLocationChip();
                if (chip) {
                    chip.disabled = false;
                    chip.textContent = 'Use my location';
                }
            },
            { enableHighAccuracy: false, timeout: 10000, maximumAge: 300000 },
        );
    }

    function bindHandoffActions() {
        const subtle = document.getElementById('ac-widget-handoff-subtle');
        const prominent = document.getElementById('ac-human-transfer');

        const handler = async () => {
            try {
                await requestHandoff();
            } catch (error) {
                if (error.status === 401 || isSessionAuthError(error.message)) {
                    showSessionRecovery();
                } else {
                    showError(error.message);
                }
            }
        };

        subtle?.addEventListener('click', handler);
        prominent?.addEventListener('click', handler);
    }

    function showLauncherAfterMinimize() {
        applyLauncherVisibility();

        if (launcherMode() === 'card') {
            clearCardReshowTimer();
            showCardLauncher();
        }
    }

    function minimizeWidgetPanel() {
        const panel = document.getElementById('ac-widget-panel');
        if (!panel) {
            return;
        }

        state.open = false;
        panel.classList.remove('open');
        showLauncherAfterMinimize();
    }

    function syncExpandedControl(panel, button) {
        panel.classList.toggle('expanded', state.expanded);
        button.textContent = state.expanded ? '⤡' : '⤢';
        button.setAttribute('aria-label', state.expanded ? 'Collapse chat' : 'Expand chat');
    }

    function toggleExpandedPanel(panel, button) {
        const messages = messagesContainer();
        const keepAtBottom = messages ? isNearBottom(messages) : true;
        const previousScrollTop = messages?.scrollTop || 0;

        state.expanded = !state.expanded;
        syncExpandedControl(panel, button);
        persistExpandedPreference();

        requestAnimationFrame(() => {
            if (!messages) {
                return;
            }

            if (keepAtBottom) {
                scrollToBottom(true);
            } else {
                messages.scrollTop = previousScrollTop;
            }
        });
    }

    // Fetch lightweight public chrome (branding + launcher + powered-by) on first render so the
    // floating launcher shows the platform logo immediately, without creating a session or
    // requiring the visitor to open the widget. Falls back silently to initials on failure.
    async function bootstrapBranding() {
        try {
            const data = await api('/bootstrap', {
                method: 'POST',
                body: JSON.stringify({ widget_key: widgetKey }),
            });

            if (!data?.configuration) {
                return;
            }

            // Do not overwrite a full configuration already loaded by an in-flight session open.
            if (!state.config) {
                state.config = data.configuration;
                injectStyles(state.config);
                applyBranding(state.config);
                showDisclosure(state.config);
            } else {
                applyLauncher();
            }
        } catch {
            // Non-fatal: keep launcher initials until the widget is opened and a session loads config.
        }
    }

    function buildUi() {
        state.expanded = loadExpandedPreference();

        const root = document.createElement('div');
        root.id = 'ac-widget-root';

        const panel = document.createElement('div');
        panel.id = 'ac-widget-panel';
        panel.classList.toggle('expanded', state.expanded);
        panel.innerHTML = `
            <div id="ac-widget-header">
                <div class="ac-header-brand">
                    <div id="ac-widget-avatar" aria-hidden="true">
                        <img id="ac-widget-avatar-image" alt="" />
                        <span id="ac-widget-avatar-fallback">AI</span>
                    </div>
                    <span id="ac-widget-title">Chat with us</span>
                </div>
                <div class="ac-header-actions">
                    <button type="button" class="ac-icon-btn" id="ac-widget-expand" aria-label="Expand chat">⤢</button>
                    <button type="button" class="ac-icon-btn" id="ac-widget-minimize" aria-label="Minimize chat">−</button>
                </div>
            </div>
            <div id="ac-widget-messages"></div>
            <div id="ac-widget-recovery">
                <p>Your previous chat session expired. You can start a fresh chat to continue.</p>
                <button type="button" id="ac-widget-new-chat">Start new chat</button>
            </div>
            <div id="ac-widget-error"></div>
            <div id="ac-widget-handoff-status" role="status" aria-live="polite"></div>
            <button id="ac-widget-location-chip" type="button">Use my location</button>
            <div id="ac-widget-statusbar">
                <div id="ac-widget-disclosure"></div>
                <button id="ac-widget-handoff-subtle" type="button">Need human help?</button>
            </div>
            <button id="ac-human-transfer" type="button">Talk to counsellor</button>
            <form id="ac-widget-form">
                <textarea id="ac-widget-input" rows="2" placeholder="Type your question..." maxlength="4000" aria-label="Message"></textarea>
                <button id="ac-widget-send" type="submit">Send</button>
            </form>
            <form id="ac-offline-form" style="display:none; gap:8px; padding:10px 12px; border-top:1px solid #374151;">
                <input id="ac-offline-name" placeholder="Your name" maxlength="120" aria-label="Your name" />
                <input id="ac-offline-email" type="email" placeholder="Email (optional)" maxlength="255" aria-label="Email" />
                <textarea id="ac-offline-message" rows="3" placeholder="How can we help?" maxlength="2000" aria-label="Offline message"></textarea>
                <button id="ac-offline-submit" type="submit">Send offline message</button>
            </form>
            <div id="ac-widget-powered-by" aria-hidden="true">
                <span class="ac-powered-chip">
                    <img id="ac-widget-powered-by-logo" alt="" />
                    <span id="ac-widget-powered-by-label"></span>
                </span>
            </div>
        `;

        const toggle = document.createElement('button');
        toggle.id = 'ac-widget-toggle';
        toggle.type = 'button';
        toggle.setAttribute('aria-label', 'Open chat');
        toggle.setAttribute('title', 'Ask AI Counsellor');
        toggle.innerHTML = '<span id="ac-widget-toggle-badge" class="ac-loading"><img id="ac-widget-toggle-logo" alt="" /></span><span id="ac-widget-toggle-fallback">AI</span>';

        const teaser = document.createElement('div');
        teaser.id = 'ac-widget-teaser';
        teaser.setAttribute('role', 'status');
        teaser.textContent = 'Ask AI Counsellor';

        const card = document.createElement('div');
        card.id = 'ac-widget-card';
        card.setAttribute('role', 'dialog');
        card.setAttribute('aria-label', 'Counsellor invitation');
        card.innerHTML = `
            <div id="ac-widget-card-inner">
                <button id="ac-widget-card-close" type="button" aria-label="Dismiss invitation">&times;</button>
                <div id="ac-widget-card-body">
                    <div id="ac-widget-card-left">
                        <div id="ac-widget-card-image-wrap">
                            <img id="ac-widget-card-image" alt="" />
                            <div id="ac-widget-card-image-fallback" aria-hidden="true"></div>
                        </div>
                        <button id="ac-widget-card-cta" type="button"></button>
                    </div>
                    <div id="ac-widget-card-copy">
                        <div id="ac-widget-card-title"></div>
                        <div id="ac-widget-card-subtitle"></div>
                        <div id="ac-widget-card-trust"></div>
                    </div>
                </div>
            </div>
        `;

        root.appendChild(teaser);
        root.appendChild(panel);
        root.appendChild(card);

        const replyToast = document.createElement('div');
        replyToast.id = 'ac-widget-reply-toast';
        replyToast.setAttribute('role', 'status');
        replyToast.innerHTML = `
            <button id="ac-widget-reply-toast-close" type="button" aria-label="Dismiss notification">&times;</button>
            <div id="ac-widget-reply-toast-title">New reply ready</div>
            <div id="ac-widget-reply-toast-body"></div>
            <button id="ac-widget-reply-toast-open" type="button">Open chat</button>
        `;
        root.appendChild(replyToast);
        root.appendChild(toggle);
        document.body.appendChild(root);

        clearLegacyCardDismissStorage();
        restoreCardCollapsedPreference();
        toggle.style.display = 'none';
        teaser.style.display = 'none';
        card.style.display = 'none';

        injectStyles(null);
        bindHandoffActions();
        const expandButton = document.getElementById('ac-widget-expand');
        if (expandButton) {
            syncExpandedControl(panel, expandButton);
        }
        document.getElementById('ac-widget-location-chip')?.addEventListener('click', () => {
            useBrowserLocation();
        });
        document.getElementById('ac-widget-reply-toast-close')?.addEventListener('click', () => {
            dismissReplyNotification();
        });
        document.getElementById('ac-widget-reply-toast-open')?.addEventListener('click', async () => {
            dismissReplyNotification();
            await openWidgetPanel();
        });

        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) {
                restoreDocumentTitle();
            }
        });

        // Subtle teaser: reveal shortly after load, auto-hide, and reappear only on hover/focus.
        toggle.addEventListener('mouseenter', () => {
            if (launcherMode() === 'circle') {
                showTeaser(4000);
            }
        });
        toggle.addEventListener('focus', () => {
            if (launcherMode() === 'circle') {
                showTeaser(4000);
            }
        });

        document.getElementById('ac-widget-card-close')?.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            dismissCardLauncher();
        });
        document.getElementById('ac-widget-card-cta')?.addEventListener('click', async (event) => {
            event.preventDefault();
            event.stopPropagation();
            await openWidgetPanel();
        });

        const messagesEl = messagesContainer();
        messagesEl?.addEventListener('scroll', () => {
            if (!messagesEl) {
                return;
            }
            state.stickToBottom = isNearBottom(messagesEl);
        });

        expandButton?.addEventListener('click', () => {
            toggleExpandedPanel(panel, expandButton);
        });

        document.getElementById('ac-widget-minimize')?.addEventListener('click', () => {
            minimizeWidgetPanel();
        });

        document.getElementById('ac-widget-new-chat')?.addEventListener('click', async () => {
            await startNewChat();
        });

        toggle.addEventListener('click', async () => {
            if (state.open) {
                minimizeWidgetPanel();

                return;
            }

            await openWidgetPanel();
        });

        panel.querySelector('#ac-widget-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            const input = panel.querySelector('#ac-widget-input');
            const value = input.value.trim();
            if (!value || !state.token || state.sessionExpired) {
                return;
            }
            input.value = '';
            await sendMessage(value);
        });

        panel.querySelector('#ac-offline-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            if (!state.token) {
                return;
            }
            const name = panel.querySelector('#ac-offline-name').value.trim();
            const email = panel.querySelector('#ac-offline-email').value.trim();
            const message = panel.querySelector('#ac-offline-message').value.trim();
            if (!message) {
                return;
            }
            try {
                await submitOffline({ name, email, message });
                panel.querySelector('#ac-offline-form').style.display = 'none';
                panel.querySelector('#ac-widget-form').style.display = 'grid';
            } catch (error) {
                if (error.status === 401 || isSessionAuthError(error.message)) {
                    showSessionRecovery();
                } else {
                    showError(error.message);
                }
            }
        });
    }

    buildUi();
    bootstrapBranding();
})();

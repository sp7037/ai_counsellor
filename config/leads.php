<?php

return [

    /*
    | Progressive lead qualification (P4C).
    | Platform defaults only — tenants may override via settings metadata later.
    */
    'progressive' => [
        'enabled' => (bool) env('LEAD_PROGRESSIVE_ENABLED', true),

        /** Visitor turns before qualification may begin after activation signals. */
        'activation_visitor_messages' => max(1, (int) env('LEAD_PROGRESSIVE_ACTIVATION_MESSAGES', 1)),

        /** Visitor turns to wait before re-asking an unanswered field. */
        'reask_after_visitor_turns' => max(1, (int) env('LEAD_PROGRESSIVE_REASK_TURNS', 2)),

        /** When true, qualification can start on first substantive knowledge answer. */
        'activate_after_knowledge_answer' => (bool) env('LEAD_PROGRESSIVE_AFTER_KNOWLEDGE', true),

        /** When true, explicit human requests activate capture immediately. */
        'activate_on_human_request' => (bool) env('LEAD_PROGRESSIVE_ON_HUMAN', true),

        /**
         * Default field order. Tenants may narrow via required/optional lists.
         *
         * @var list<string>
         */
        'field_order' => [
            'full_name',
            'mobile',
            'location',
            'class_12_passing_year',
            'class_12_subjects',
            'interested_entity',
            'preferred_contact_time',
            'email',
            'start_timeline',
        ],

        /** @var list<string> */
        'required_fields' => [
            'full_name',
            'mobile',
        ],

        /** @var list<string> */
        'optional_fields' => [
            'location',
            'class_12_passing_year',
            'class_12_subjects',
            'interested_entity',
            'preferred_contact_time',
            'email',
            'start_timeline',
        ],

        /** Fields that must be present for contact-ready (in addition to required). */
        'contact_ready_fields' => [
            'full_name',
            'mobile',
        ],

        'email_required' => (bool) env('LEAD_PROGRESSIVE_EMAIL_REQUIRED', false),
        'preferred_contact_time_required' => (bool) env('LEAD_PROGRESSIVE_PREFERRED_TIME_REQUIRED', false),
        'location_required' => (bool) env('LEAD_PROGRESSIVE_LOCATION_REQUIRED', false),
        'interested_entity_required' => (bool) env('LEAD_PROGRESSIVE_ENTITY_REQUIRED', false),
        'start_timeline_required' => (bool) env('LEAD_PROGRESSIVE_TIMELINE_REQUIRED', false),

        /**
         * Do not append personal-data questions onto these assistant reply types.
         *
         * @var list<string>
         */
        'skip_question_on_reply_types' => [
            'clarification',
            'conversational_intent',
            'provider_unavailable',
        ],
    ],

];

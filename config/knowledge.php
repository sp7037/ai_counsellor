<?php

return [

    'max_items' => 500,
    'max_title_length' => 200,
    'max_body_length' => 20000,
    'max_search_query_length' => 2000,
    'max_search_results' => 20,
    'max_document_size_kb' => 10240,
    'allowed_document_mimes' => [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'text/plain',
    ],
    'supported_currencies' => ['INR', 'USD', 'GBP', 'EUR'],
    'max_import_rows' => 500,

    'retrieval' => [
        'min_score' => 35,
        'candidate_limit' => 40,
        'entity_title_boost' => 100,
        'entity_body_boost' => 60,
        'intent_title_boost' => 50,
        'phrase_boost' => 40,
        'token_title_boost' => 12,
        'token_body_boost' => 5,
        'min_token_coverage' => 0.34,
    ],

    'fallback' => [
        'contact_after_failures' => 2,
        'clarification_first' => true,
    ],

];

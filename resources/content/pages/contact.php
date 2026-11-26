<?php

return [
    'seo_title' => 'Contact Growvia: Setup, Billing & Support',
    'seo_description' => 'Questions about Growvia on your Shopify store: installing, setup, billing or something not working? A real person replies within one business day.',
    'eyebrow' => 'Contact',
    'title' => 'Talk to *a real person.*',
    'lead' => 'Questions before installing, help with setup, plans and billing, or something not working on your store — send a message and you\'ll get a reply within one business day.',
    'links' => [
        ['title' => 'Help Center', 'text' => 'Guides for every feature and setting.', 'href' => '/help'],
        ['title' => 'How it works', 'text' => 'From install to measured results.', 'href' => '/how-it-works'],
    ],
    'merchant' => [
        'title' => 'Already a merchant?',
        'text' => 'Use Support inside the app — it includes your store details, so we can look into things straight away.',
    ],
    'form' => [
        'title' => 'Send a message',
        'name' => 'Your name',
        'email' => 'Email',
        'company' => 'Company (optional)',
        'store_url' => 'Shopify store URL',
        'store_placeholder' => 'yourstore.myshopify.com',
        'topic' => 'Topic',
        'topic_placeholder' => 'Choose a topic',
        // Labels for App\Models\ContactSubmission::TOPICS (the only topics accepted).
        'topics' => [
            'Before installing' => 'Question before installing',
            'Setup' => 'Help setting up Growvia',
            'Billing' => 'Plans and billing',
            'Problem' => 'Something isn\'t working',
            'Feature request' => 'Feature request',
        ],
        'message' => 'Message',
        'captcha' => 'Quick check',
        'send' => 'Send message',
        'privacy' => 'By sending, you agree to the [Privacy Policy](/privacy).',
        'sent' => 'Thanks — your message is in. You\'ll get a reply within one business day.',
        'failed' => 'Your message couldn\'t be sent. Please try again in a moment.',
    ],
];

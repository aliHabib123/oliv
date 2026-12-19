<?php

// Card 5.3: the client's app status, on the Overview and in the status email (App\Enums\AppStatus).
return [
    'setting_up' => [
        'label' => 'Setting up',
        'description' => 'We are getting your app ready: connecting your store and setting up your content and branding.',
    ],
    'submitted' => [
        'label' => 'Submitted to YottoCode',
        'description' => 'You sent us your app. We check your setup and start building it for the App Store and Google Play.',
    ],
    'building' => [
        'label' => 'Building',
        'description' => 'We are building your app for the App Store and Google Play.',
    ],
    'in_review' => [
        'label' => 'In review',
        'description' => 'Apple and Google are reviewing your app. This usually takes a few days.',
    ],
    'needs_action' => [
        'label' => 'Needs your action',
        'description' => 'We need something from you before your app can move on.',
    ],
    'live' => [
        'label' => 'Live',
        'description' => 'Your app is in the App Store and Google Play. Shoppers can download it.',
    ],

    'email' => [
        'subject' => 'Your app is now: :status',
        'greeting' => 'Hi :name,',
        'intro' => 'Your :client app has a new status: :status.',
        'reason_heading' => 'What we need from you:',
        'button' => 'Open your dashboard',
        'outro' => 'If you have any questions, email us at :email or reply to this email.',
        'signoff' => 'The YottoCode team',
    ],
];

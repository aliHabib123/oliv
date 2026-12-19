<?php

// Cards 5.3 and 10.4: the client's app status per platform, on the Overview and in the status email (App\Enums\AppStatus).
return [
    'setting_up' => [
        'label' => 'Setting up',
        'description' => 'We are getting your app ready: connecting your store and setting up your content and branding.',
    ],
    'submitted' => [
        'label' => 'Submitted to YottoCode',
        'description' => 'You sent us your app. We check your setup and start building it for the App Store and Google Play.',
    ],
    'reviewing' => [
        'label' => 'In review by YottoCode',
        'description' => 'We are checking your setup before we build your app.',
    ],
    'building' => [
        'label' => 'Building',
        'description' => 'We are building your app.',
    ],
    'test_ready' => [
        'label' => 'Test version ready',
        'description' => 'A test version of your app is ready. Install it, check it, then approve it or tell us what to fix.',
    ],
    'approved' => [
        'label' => 'Approved by you',
        'description' => 'You approved the test version. We submit your app to the store next.',
    ],
    'store_submitted' => [
        'label' => 'Submitted to the store',
        'label_ios' => 'Submitted to the App Store',
        'label_android' => 'Submitted to Google Play',
        'description' => 'We sent your app to the store for review.',
    ],
    'in_review' => [
        'label' => 'In store review',
        'description' => 'Apple and Google are reviewing your app. This usually takes a few days.',
    ],
    'live' => [
        'label' => 'Live',
        'description' => 'Your app is in the store. Shoppers can download it.',
    ],
    'needs_action' => [
        'label' => 'Needs your action',
        'description' => 'We need something from you before your app can move on.',
    ],
    'rejected' => [
        'label' => 'Rejected by the store',
        'label_ios' => 'Rejected by Apple',
        'label_android' => 'Rejected by Google',
        'description' => 'The store did not accept your app yet. We fix what they asked for and send it again.',
    ],

    'platforms' => [
        'ios' => 'iOS',
        'android' => 'Android',
    ],

    'email' => [
        'subject' => 'Your app is now: :status',
        'subject_platform' => 'Your :platform app is now: :status',
        'greeting' => 'Hi :name,',
        'intro' => 'Your :client app has a new status: :status.',
        'intro_platform' => 'Your :client app for :platform has a new status: :status.',
        'reason_heading' => 'What we need from you:',
        'rejected_heading' => 'What the store said:',
        'note_heading' => 'From YottoCode:',
        'test_link' => 'Install the test version: :link',
        'test_next' => 'When you have checked it, approve it or report a problem on your dashboard.',
        'button' => 'Open your dashboard',
        'outro' => 'If you have any questions, email us at :email or reply to this email.',
        'signoff' => 'The YottoCode team',
    ],
];

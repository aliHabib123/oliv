<?php

// Card 10.6: the email to a client about new messages from YottoCode (App\Notifications\NewMessages).
return [
    // On the client's timeline and in their email when a request is answered (ClientRequests).
    'request_answered_note' => 'Thanks for your answer.',
    'email' => [
        'subject_one' => 'A new message from YottoCode',
        'subject_many' => ':count new messages from YottoCode',
        'greeting' => 'Hi :name,',
        'intro_one' => 'YottoCode wrote to you about your :client app:',
        'intro_many' => 'YottoCode sent you :count messages about your :client app:',
        'button' => 'Read and reply',
        'signoff' => 'The YottoCode team',
    ],
];

<?php

// Card 10.6: رسالة البريد إلى العميل عن الرسائل الجديدة من YottoCode (App\Notifications\NewMessages).
return [
    // On the client's timeline and in their email when a request is answered (ClientRequests).
    'request_answered_note' => 'شكرًا على إجابتك.',
    'email' => [
        'subject_one' => 'رسالة جديدة من YottoCode',
        'subject_many' => 'رسائل جديدة من YottoCode (:count)',
        'greeting' => 'مرحبًا :name،',
        'intro_one' => 'كتب إليك فريق YottoCode بخصوص تطبيق :client:',
        'intro_many' => 'أرسل إليك فريق YottoCode رسائل بخصوص تطبيق :client (:count):',
        'button' => 'اقرأ وردّ',
        'signoff' => 'فريق YottoCode',
    ],
];

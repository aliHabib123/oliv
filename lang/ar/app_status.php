<?php

// Card 5.3: حالة تطبيق العميل، في لوحة التحكم وفي رسالة تغيّر الحالة (App\Enums\AppStatus).
return [
    'setting_up' => [
        'label' => 'قيد الإعداد',
        'description' => 'نجهّز تطبيقك الآن: نربط متجرك ونُعِدّ المحتوى والهوية البصرية.',
    ],
    'submitted' => [
        'label' => 'أُرسل إلى YottoCode',
        'description' => 'أرسلت إلينا تطبيقك. سنراجع إعداداتك ونبدأ ببنائه لمتجرَي App Store وGoogle Play.',
    ],
    'building' => [
        'label' => 'قيد البناء',
        'description' => 'نبني تطبيقك الآن لمتجرَي App Store وGoogle Play.',
    ],
    'in_review' => [
        'label' => 'قيد المراجعة',
        'description' => 'تراجع Apple وGoogle تطبيقك الآن، وتستغرق المراجعة عادةً بضعة أيام.',
    ],
    'needs_action' => [
        'label' => 'بانتظار إجراء منك',
        'description' => 'نحتاج إلى أمر منك قبل أن نتابع العمل على تطبيقك.',
    ],
    'live' => [
        'label' => 'متاح الآن',
        'description' => 'تطبيقك متاح على App Store وGoogle Play، ويمكن للمتسوّقين تنزيله.',
    ],

    'email' => [
        'subject' => 'حالة تطبيقك الآن: :status',
        'greeting' => 'مرحبًا :name،',
        'intro' => 'تغيّرت حالة تطبيق :client إلى: :status.',
        'reason_heading' => 'ما نحتاجه منك:',
        'button' => 'افتح لوحة التحكم',
        'outro' => 'إن كانت لديك أي أسئلة، فراسلنا على :email أو ردّ على هذه الرسالة.',
        'signoff' => 'فريق YottoCode',
    ],
];

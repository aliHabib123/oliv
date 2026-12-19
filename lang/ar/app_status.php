<?php

// Cards 5.3 و10.4: حالة تطبيق العميل لكل منصة، في لوحة التحكم وفي رسالة تغيّر الحالة (App\Enums\AppStatus).
return [
    'setting_up' => [
        'label' => 'قيد الإعداد',
        'description' => 'نجهّز تطبيقك الآن: نربط متجرك ونُعِدّ المحتوى والهوية البصرية.',
    ],
    'submitted' => [
        'label' => 'أُرسل إلى YottoCode',
        'description' => 'أرسلت إلينا تطبيقك. سنراجع إعداداتك ونبدأ ببنائه لمتجرَي App Store وGoogle Play.',
    ],
    'reviewing' => [
        'label' => 'قيد المراجعة لدى YottoCode',
        'description' => 'نراجع إعداداتك قبل أن نبني تطبيقك.',
    ],
    'building' => [
        'label' => 'قيد البناء',
        'description' => 'نبني تطبيقك الآن.',
    ],
    'test_ready' => [
        'label' => 'النسخة التجريبية جاهزة',
        'description' => 'نسخة تجريبية من تطبيقك جاهزة. ثبّتها وتحقّق منها، ثم وافق عليها أو أخبرنا بما يجب إصلاحه.',
    ],
    'approved' => [
        'label' => 'وافقتَ عليه',
        'description' => 'وافقتَ على النسخة التجريبية، وسنرسل تطبيقك إلى المتجر بعد ذلك.',
    ],
    'store_submitted' => [
        'label' => 'أُرسل إلى المتجر',
        'label_ios' => 'أُرسل إلى App Store',
        'label_android' => 'أُرسل إلى Google Play',
        'description' => 'أرسلنا تطبيقك إلى المتجر لمراجعته.',
    ],
    'in_review' => [
        'label' => 'قيد مراجعة المتجر',
        'description' => 'تراجع Apple وGoogle تطبيقك الآن، وتستغرق المراجعة عادةً بضعة أيام.',
    ],
    'live' => [
        'label' => 'متاح الآن',
        'description' => 'تطبيقك متاح في المتجر، ويمكن للمتسوّقين تنزيله.',
    ],
    'needs_action' => [
        'label' => 'بانتظار إجراء منك',
        'description' => 'نحتاج إلى أمر منك قبل أن نتابع العمل على تطبيقك.',
    ],
    'rejected' => [
        'label' => 'رفضه المتجر',
        'label_ios' => 'رفضته Apple',
        'label_android' => 'رفضته Google',
        'description' => 'لم يقبل المتجر تطبيقك بعد. سنصلح ما طلبه ونرسله مجددًا.',
    ],

    'platforms' => [
        'ios' => 'iOS',
        'android' => 'Android',
    ],

    'email' => [
        'subject' => 'حالة تطبيقك الآن: :status',
        'subject_platform' => 'حالة تطبيقك على :platform الآن: :status',
        'greeting' => 'مرحبًا :name،',
        'intro' => 'تغيّرت حالة تطبيق :client إلى: :status.',
        'intro_platform' => 'تغيّرت حالة تطبيق :client على :platform إلى: :status.',
        'reason_heading' => 'ما نحتاجه منك:',
        'rejected_heading' => 'ما قاله المتجر:',
        'note_heading' => 'من YottoCode:',
        'test_link' => 'ثبّت النسخة التجريبية: :link',
        'test_next' => 'بعد التحقق منها، وافق عليها أو أبلغ عن مشكلة من لوحة التحكم.',
        'button' => 'افتح لوحة التحكم',
        'outro' => 'إن كانت لديك أي أسئلة، فراسلنا على :email أو ردّ على هذه الرسالة.',
        'signoff' => 'فريق YottoCode',
    ],
];

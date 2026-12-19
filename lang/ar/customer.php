<?php

// Shopper-facing messages of /v1/customer/* (card 2.4). Keep lang/en/customer.php in step.
return [
    'errors' => [
        'token_missing' => 'سجّل الدخول للمتابعة.',
        'token_invalid' => 'انتهت جلستك. يرجى تسجيل الدخول مرة أخرى.',
        'invalid_credentials' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة.',
        'not_found' => 'لم نتمكن من العثور على ما طلبته.',
        'validation_failed' => 'يرجى التحقق من الحقول المحددة.',
        'wishlist_full' => 'قائمة المفضلة ممتلئة. احذف بعض المنتجات لحفظ منتجات جديدة.',
        'rate_limited' => 'محاولات كثيرة جدًا. يرجى المحاولة مرة أخرى بعد دقيقة.',
        'store_unavailable' => 'المتجر غير متاح حاليًا. يرجى المحاولة مرة أخرى بعد قليل.',
        'client_not_found' => 'هذا التطبيق غير مُعدّ بعد.',
        'landing_page_not_found' => 'هذه الصفحة لم تعد متاحة.',
        'sign_in_not_offered' => 'طريقة تسجيل الدخول هذه غير متاحة لهذا المتجر.',
        'email_unverified' => 'بريدك الإلكتروني غير مؤكد. أكّده لدى مزوّد حسابك، أو سجّل الدخول بطريقة أخرى.',
        'account_exists_sign_in_with_password' => 'يوجد حساب بهذا البريد الإلكتروني. سجّل الدخول ببريدك الإلكتروني وكلمة المرور.',
    ],

    'input' => [
        'taken' => ':attribute مستخدم بالفعل.',
        'invalid' => ':attribute غير صالح.',
        'blank' => ':attribute مطلوب.',
        'too_short' => ':attribute قصير جدًا.',
        'too_long' => ':attribute طويل جدًا.',
        'not_supported' => 'لا يمكن تغيير :attribute هنا. غيّره حيث سجّلت الدخول.',
        'email' => [
            'taken' => 'يوجد حساب بهذا البريد الإلكتروني بالفعل.',
        ],
        'current_password' => [
            'invalid' => 'كلمة المرور الحالية غير صحيحة.',
        ],
        'province_code' => [
            'invalid' => ':attribute غير صالحة لهذا البلد.',
        ],
        'addresses' => [
            'limit_reached' => 'يمكنك حفظ 100 عنوان كحد أقصى. احذف عنوانًا لإضافة عنوان جديد.',
        ],
        'fields' => [
            'blank' => 'أرسل حقلًا واحدًا على الأقل لتغييره.',
        ],
    ],

    'messages' => [
        'logged_out' => 'تم تسجيل خروجك.',
        'reset_sent' => 'إذا كان هناك حساب بهذا البريد الإلكتروني، فقد أرسلنا رابطًا لإعادة تعيين كلمة المرور.',
        'deleted' => 'استلمنا طلبك. سيتم حذف حسابك وبياناتك الشخصية.',
    ],
];

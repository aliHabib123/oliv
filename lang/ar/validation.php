<?php

// Arabic validation messages for the rules the shopper-facing API uses. Missing lines fall
// back to English.
return [
    'array' => 'يجب أن يكون :attribute قائمة.',
    'boolean' => 'يجب أن تكون قيمة :attribute صحيحة أو خاطئة.',
    'distinct' => 'يحتوي :attribute على قيمة مكررة.',
    'email' => 'يجب أن يكون :attribute عنوان بريد إلكتروني صحيحًا.',
    'integer' => 'يجب أن يكون :attribute عددًا صحيحًا.',
    'max' => [
        'array' => 'يجب ألا يحتوي :attribute على أكثر من :max عنصر.',
        'numeric' => 'يجب ألا تكون قيمة :attribute أكبر من :max.',
        'string' => 'يجب ألا يزيد :attribute عن :max حرفًا.',
    ],
    'min' => [
        'array' => 'يجب أن يحتوي :attribute على :min عنصر على الأقل.',
        'numeric' => 'يجب أن تكون قيمة :attribute :min على الأقل.',
        'string' => 'يجب أن يتكون :attribute من :min أحرف على الأقل.',
    ],
    'regex' => 'صيغة :attribute غير صحيحة.',
    'required' => 'حقل :attribute مطلوب.',
    'required_with' => 'حقل :attribute مطلوب عند إدخال :values.',
    'size' => [
        'string' => 'يجب أن يتكون :attribute من :size أحرف.',
    ],
    'string' => 'يجب أن يكون :attribute نصًا.',

    'attributes' => [
        'email' => 'البريد الإلكتروني',
        'password' => 'كلمة المرور',
        'current_password' => 'كلمة المرور الحالية',
        'first_name' => 'الاسم الأول',
        'last_name' => 'اسم العائلة',
        'phone' => 'رقم الهاتف',
        'accepts_marketing' => 'تفضيل الرسائل التسويقية',
        'address1' => 'العنوان',
        'address2' => 'الشقة أو المبنى',
        'city' => 'المدينة',
        'province' => 'المنطقة',
        'province_code' => 'الإمارة أو المحافظة',
        'country_code' => 'الدولة',
        'zip' => 'الرمز البريدي',
        'is_default' => 'العنوان الافتراضي',
        'id' => 'المعرّف',
        'product_ids' => 'المنتجات',
        'first' => 'عدد الطلبات',
        'after' => 'مؤشر الصفحة',
    ],
];

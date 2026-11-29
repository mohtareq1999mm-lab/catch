<?php

return [
    'audit' => [
        'override_reason_required' => 'يتطلب تغيير مزود الشحن سبباً لا يتجاوز 500 حرف.',
        'provider_overridden' => 'تم تغيير مزود الشحن بواسطة المدير',
    ],
    'provider_shipment_id_invalid' => 'يجب أن يكون معرّف الشحنة لدى المزود نصاً غير فارغ لا يتجاوز 191 حرفاً.',
    'provider_shipment_id_duplicate' => 'معرّف الشحنة لدى المزود مستخدم بالفعل في نطاق المزود والوضع نفسه.',
    'webhook_accepted' => 'تم استقبال إشعار الشحن بنجاح.',
    'webhook_duplicate' => 'تم تسجيل إشعار الشحن مسبقاً.',
    'webhook_invalid_signature' => 'توقيع إشعار الشحن غير صالح.',
    'webhook_invalid_payload' => 'بيانات إشعار الشحن غير صالحة.',
    'webhook_rate_limited' => 'تم تجاوز عدد إشعارات الشحن المسموح بها. يُرجى المحاولة لاحقاً.',
    'webhook_unavailable' => 'التحقق من إشعار الشحن غير متاح حالياً.',
    'representative_profile_required' => 'يلزم وجود ملف ممثل توصيل نشط.',
    'delivery_attempt' => [
        'representative_required' => 'يلزم ملف ممثل توصيل نشط.',
        'invalid_status' => 'حالة محاولة التوصيل غير صالحة.',
        'reason_required' => 'يلزم سبب عندما تكون الحالة "أخرى".',
        'assignment_inactive' => 'التكليف غير نشط.',
        'max_exceeded' => 'تم تجاوز الحد الأقصى لمحاولات التوصيل (:max).',
        'number_conflict' => 'تعارض في رقم محاولة التوصيل؛ لا يُسمح بإعادة المحاولة بعد الحد الأقصى.',
    ],
];

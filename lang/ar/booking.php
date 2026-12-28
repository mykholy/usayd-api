<?php

return [
    'errors' => [
        'booking_slot_unavailable' => 'الموعد المحدد لم يعد متاحاً للحجز.',
        'booking_slot_elapsed' => 'الموعد المحدد قد بدأ بالفعل أو انتهى.',
        'booking_entitlement_unavailable' => 'لا يوجد رصيد اشتراك نشط متاح لهذا الحجز.',
        'booking_learner_overlap' => 'لديك حصة أخرى مجدولة في نفس هذا الوقت.',
        'booking_teacher_unavailable' => 'المعلم المحدد غير متاح للحجز حالياً.',
        'booking_program_mismatch' => 'الموعد المحدد لا يطابق برنامج الحجز.',
        'booking_cannot_be_cancelled' => 'لا يمكن إلغاء هذا الحجز في حالته الحالية.',
        'booking_cannot_be_rescheduled' => 'لا يمكن إعادة جدولة هذا الحجز في حالته الحالية.',
        'booking_already_started' => 'لا يمكن تعديل الحجوزات التي بدأت بالفعل.',
        'booking_same_slot' => 'يرجى اختيار موعد مختلف لإعادة جدولة الحجز.',
        'availability_slot_overlap' => 'يتعارض هذا الموعد مع موعد توافر آخر موجود مسبقاً.',
        'availability_slot_booked' => 'لا يمكن حذف هذا الموعد لوجود حجز نشط مرتبط به.',
        'availability_slot_has_history' => 'لا يمكن حذف هذا الموعد لارتباطه بسجل حجوزات سابقة.',
        'availability_teacher_invalid' => 'المستخدم المحدد ليس حساب معلم نشط.',
        'dst_gap' => 'الوقت المحلي المطلوب غير موجود بسبب الانتقال إلى التوقيت الصيفي.',
        'dst_ambiguous_needs_resolution' => 'الوقت المحلي المطلوب يتكرر مرتين بسبب انتهاء التوقيت الصيفي. يرجى تحديد dst_resolution.',
        'booking_invalid_timezone' => 'معرّف المنطقة الزمنية المقدم غير صالح.',
    ],
    'validation' => [
        'max_query_range' => 'الحد الأقصى لنطاق البحث هو 31 يوماً.',
        'slot_must_be_future' => 'يجب أن يبدأ موعد التوافر في المستقبل.',
        'slot_end_after_start' => 'يجب أن يبدأ كل موعد في المستقبل وأن ينتهي بعد وقت بدايته.',
        'slot_duration_range' => 'يجب أن تكون مدة موعد التوافر بين :min و:max دقيقة.',
        'invalid_teacher' => 'يجب أن يكون المستخدم المحدد معلماً نشطاً.',
        'invalid_timezone' => 'يجب أن تكون المنطقة الزمنية معرّف IANA صالحاً.',
        'invalid_datetime' => 'قيمة التاريخ أو الوقت المقدمة غير صالحة.',
        'dst_resolution_invalid' => 'يجب أن تكون قيمة dst_resolution إما "earlier" أو "later" أو إزاحة UTC مطابقة.',
    ],
];

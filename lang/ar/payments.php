<?php

declare(strict_types=1);

return [
    'sandbox_disabled' => 'المدفوعات التجريبية معطلة حاليا.',
    'invalid_webhook_signature' => 'توقيع إشعار الدفع مفقود أو غير صالح.',
    'invalid_webhook_timestamp' => 'الطابع الزمني لإشعار الدفع مفقود أو غير صالح أو خارج نطاق القبول المسموح به.',
    'webhook_provider_mismatch' => 'مزود إشعار الدفع لا يطابق مزود المعاملة المسجل.',
    'webhook_payload_mismatch' => 'تمت معالجة حدث إشعار الدفع بالمعرف نفسه مسبقا ببيانات مختلفة.',
    'webhook_amount_mismatch' => 'مبلغ إشعار الدفع لا يطابق مبلغ المعاملة المسجل.',
    'webhook_currency_mismatch' => 'عملة إشعار الدفع لا تطابق عملة المعاملة المسجلة.',
    'webhook_invalid_state' => 'لا يمكن نقل المعاملة إلى الحالة المطلوبة في وضعها الحالي.',
    'subscription_invalid_transition' => 'لا يمكن تنفيذ الإجراء المطلوب على الاشتراك في حالته الحالية.',
    'subscription_already_cancelled' => 'تم إلغاء هذا الاشتراك مسبقا.',
    'refund_not_eligible' => 'لا توجد دفعة ناجحة مؤهلة لطلب الاسترداد لهذا الاشتراك.',
    'refund_already_requested' => 'تم تقديم طلب استرداد أو إتمامه مسبقا لهذه الدفعة.',
    'quote_overrides_prohibited' => 'يتم احتساب الخصم والضريبة من الخادم ولا يمكن تمريرهما من العميل.',
    'invalid_quote_amounts' => 'قيم عرض السعر المحتسبة غير صالحة.',
    'payment_plan_unavailable' => 'باقة الاشتراك المطلوبة غير متاحة.',
    'payment_not_found' => 'معاملة الدفع المطلوبة غير موجودة.',
    'subscription_not_found' => 'الاشتراك المطلوب غير موجود.',
    'receipt_unavailable' => 'يتوفر الإيصال فقط للمدفوعات المكتملة بنجاح.',
    'receipt_tax_note' => 'إيصال دفع تجريبي. تخضع المعالجة الضريبية لاعتماد المالك والشؤون القانونية.',
];

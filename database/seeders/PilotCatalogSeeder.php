<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Database\Seeder;

final class PilotCatalogSeeder extends Seeder
{
    /**
     * Non-destructive, idempotent seed for the Egypt pilot catalog.
     * Uses firstOrCreate so existing operator customizations are never overwritten.
     */
    public function run(): void
    {
        Market::query()->firstOrCreate(
            ['code' => 'EG'],
            [
                'name_ar' => 'مصر',
                'name_en' => 'Egypt',
                'currency_code' => 'EGP',
                'is_active' => true,
                'default_timezone' => 'Africa/Cairo',
                'waitlist_only' => true,
            ],
        );

        $programs = [
            [
                'slug' => 'quran-memorization',
                'title_ar' => 'حفظ القرآن الكريم',
                'title_en' => 'Quran Memorization',
                'summary_ar' => 'برنامج فردي متدرج لحفظ القرآن الكريم ومراجعته مع معلمين مجازين.',
                'summary_en' => 'Structured 1:1 Quran memorization and revision track with certified teachers.',
                'description_ar' => 'خطة حفظ ومراجعة مخصصة للبالغين تشمل التسميع المباشر، وتقارير متابعة دورية، وتدرجاً يناسب وقت المتعلم.',
                'description_en' => 'A personalized adult memorization and revision plan featuring live recitation, structured follow-up reports, and flexible pacing.',
                'level' => 'all_levels',
                'audience' => 'adult',
                'duration_minutes' => 45,
                'is_published' => true,
                'sort_order' => 10,
                'plan' => [
                    'code' => 'eg-quran-monthly',
                    'name_ar' => 'باقة حفظ القرآن الشهرية (مصر)',
                    'name_en' => 'Quran Memorization Monthly (Egypt)',
                    'unit_amount_minor' => 120000,
                    'lessons_per_month' => 8,
                ],
            ],
            [
                'slug' => 'tajweed',
                'title_ar' => 'التجويد وإتقان التلاوة',
                'title_en' => 'Tajweed & Recitation Mastery',
                'summary_ar' => 'تصحيح مخارج الحروف وتطبيق أحكام التجويد عملياً في جلسات فردية.',
                'summary_en' => 'Practical articulation and Tajweed mastery through focused 1:1 recitation sessions.',
                'description_ar' => 'برنامج عملي لتصحيح التلاوة وتطبيق أحكام النون والميم والمدود مع تغذية راجعة مكتوبة بعد كل حصة.',
                'description_en' => 'A hands-on program improving recitation accuracy and applying core Tajweed rules with written feedback after each lesson.',
                'level' => 'beginner',
                'audience' => 'adult',
                'duration_minutes' => 45,
                'is_published' => true,
                'sort_order' => 20,
                'plan' => [
                    'code' => 'eg-tajweed-monthly',
                    'name_ar' => 'باقة التجويد الشهرية (مصر)',
                    'name_en' => 'Tajweed Monthly (Egypt)',
                    'unit_amount_minor' => 100000,
                    'lessons_per_month' => 8,
                ],
            ],
            [
                'slug' => 'arabic',
                'title_ar' => 'اللغة العربية للقرآن',
                'title_en' => 'Arabic for Quran',
                'summary_ar' => 'تأسيس عملي في القراءة والمفردات والتراكيب العربية لفهم النص القرآني.',
                'summary_en' => 'Foundational Arabic reading, vocabulary, and grammar geared toward Quran comprehension.',
                'description_ar' => 'مسار للبالغين يجمع بين بناء المفردات والقواعد التطبيقية وقراءة النصوص القرآنية بإشراف معلم متخصص.',
                'description_en' => 'An adult learning path combining vocabulary building, applied grammar, and guided Quranic text reading with a dedicated teacher.',
                'level' => 'beginner',
                'audience' => 'adult',
                'duration_minutes' => 45,
                'is_published' => true,
                'sort_order' => 30,
                'plan' => [
                    'code' => 'eg-arabic-monthly',
                    'name_ar' => 'باقة اللغة العربية الشهرية (مصر)',
                    'name_en' => 'Arabic Monthly (Egypt)',
                    'unit_amount_minor' => 95000,
                    'lessons_per_month' => 8,
                ],
            ],
        ];

        foreach ($programs as $entry) {
            $plan = $entry['plan'];
            unset($entry['plan']);

            $program = Program::query()->firstOrCreate(
                ['slug' => $entry['slug']],
                $entry,
            );

            PricingPlan::query()->firstOrCreate(
                ['code' => $plan['code']],
                [
                    'market_code' => 'EG',
                    'program_id' => $program->id,
                    'name_ar' => $plan['name_ar'],
                    'name_en' => $plan['name_en'],
                    'currency_code' => 'EGP',
                    'unit_amount_minor' => $plan['unit_amount_minor'],
                    'fraction_digits' => 2,
                    'lessons_per_month' => $plan['lessons_per_month'],
                    'billing_period' => 'monthly',
                    'is_active' => true,
                ],
            );
        }
    }
}

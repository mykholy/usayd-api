<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Queries;

use DateTimeImmutable;
use DateTimeZone;

final class ListTimezones
{
    private const ARABIC_LABELS = [
        'Africa/Cairo' => 'القاهرة',
        'Asia/Riyadh' => 'الرياض',
        'Asia/Dubai' => 'دبي',
        'Asia/Qatar' => 'الدوحة',
        'Asia/Kuwait' => 'الكويت',
        'Asia/Bahrain' => 'البحرين',
        'Asia/Muscat' => 'مسقط',
        'UTC' => 'التوقيت العالمي',
    ];

    /**
     * @return list<array<string, string>>
     */
    public function execute(?string $search, ?string $country, DateTimeImmutable $instant): array
    {
        $identifiers = $country === null
            ? DateTimeZone::listIdentifiers()
            : DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country);
        sort($identifiers, SORT_STRING);

        $items = [];
        foreach ($identifiers as $id) {
            $segments = explode('/', $id);
            $city = str_replace('_', ' ', end($segments));
            $arabic = self::ARABIC_LABELS[$id] ?? null;

            if ($search !== null && ! str_contains(mb_strtolower($id.' '.$city.' '.($arabic ?? '')), mb_strtolower($search))) {
                continue;
            }

            $item = [
                'id' => $id,
                'city_label_en' => $city,
                'utc_offset_now' => $instant->setTimezone(new DateTimeZone($id))->format('P'),
            ];
            if ($arabic !== null) {
                $item['city_label_ar'] = $arabic;
            }
            $items[] = $item;
        }

        return $items;
    }
}

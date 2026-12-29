<?php

use App\Modules\Booking\Infrastructure\Providers\BookingServiceProvider;
use App\Modules\Catalog\Infrastructure\Providers\CatalogServiceProvider;
use App\Modules\Classroom\Infrastructure\Providers\ClassroomServiceProvider;
use App\Modules\Payments\Infrastructure\Providers\PaymentsServiceProvider;
use App\Modules\Teachers\Infrastructure\Providers\TeachersServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    CatalogServiceProvider::class,
    BookingServiceProvider::class,
    ClassroomServiceProvider::class,
    PaymentsServiceProvider::class,
    TeachersServiceProvider::class,
];

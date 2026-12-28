<?php

declare(strict_types=1);

namespace App\Modules\Booking\Infrastructure\Providers;

use App\Modules\Booking\Application\Ports\AvailableSlotReader;
use App\Modules\Booking\Application\Ports\BookingReader;
use App\Modules\Booking\Application\Ports\BookingReservationTransaction;
use App\Modules\Booking\Application\Ports\TeacherStatusReader;
use App\Modules\Booking\Contracts\LessonBookingAccess;
use App\Modules\Booking\Infrastructure\Persistence\EloquentAvailableSlotReader;
use App\Modules\Booking\Infrastructure\Persistence\EloquentBookingReader;
use App\Modules\Booking\Infrastructure\Persistence\EloquentBookingReservationTransaction;
use App\Modules\Booking\Infrastructure\Persistence\EloquentTeacherStatusReader;
use Illuminate\Support\ServiceProvider;

final class BookingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AvailableSlotReader::class, EloquentAvailableSlotReader::class);
        $this->app->bind(BookingReader::class, EloquentBookingReader::class);
        $this->app->bind(LessonBookingAccess::class, EloquentBookingReader::class);
        $this->app->bind(BookingReservationTransaction::class, EloquentBookingReservationTransaction::class);
        $this->app->bind(TeacherStatusReader::class, EloquentTeacherStatusReader::class);
    }
}

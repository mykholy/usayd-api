<?php

declare(strict_types=1);

namespace App\Modules\Chat\Domain;

enum ReportStatus: string
{
    case Open = 'open';
    case UnderReview = 'under_review';
    case Resolved = 'resolved';
    case Dismissed = 'dismissed';
}

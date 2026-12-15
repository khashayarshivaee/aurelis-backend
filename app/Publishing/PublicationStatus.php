<?php

namespace App\Publishing;

enum PublicationStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Cancelled = 'cancelled';
    case NeedsReview = 'needs_review';
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Published = 'published';
    case Failed = 'failed';
}

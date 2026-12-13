<?php

namespace Tests\Unit;

use App\Publishing\Destination;
use App\Publishing\DestinationStatuses;
use App\Publishing\PublicationStatus;
use PHPUnit\Framework\TestCase;

class DestinationStatusesTest extends TestCase
{
    public function test_destinations_have_independent_states(): void
    {
        $statuses = new DestinationStatuses;
        $statuses->set(Destination::Website, PublicationStatus::Published);
        $this->assertNull($statuses->forDestination(Destination::Instagram));
        $statuses->set(Destination::Instagram, PublicationStatus::Failed);
        $this->assertSame(PublicationStatus::Published, $statuses->forDestination(Destination::Website));
        $this->assertSame(PublicationStatus::Failed, $statuses->forDestination(Destination::Instagram));
    }
}

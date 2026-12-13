<?php

namespace App\Publishing;

final class DestinationStatuses
{
    /** @var array<string, PublicationStatus> */
    private array $statuses = [];

    public function set(Destination $destination, PublicationStatus $status): void
    {
        $this->statuses[$destination->value] = $status;
    }

    public function forDestination(Destination $destination): ?PublicationStatus
    {
        return $this->statuses[$destination->value] ?? null;
    }
}

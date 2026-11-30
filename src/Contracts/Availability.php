<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Contracts;

use Deinte\SupportChat\Enums\AvailabilityStatus;

interface Availability
{
    public function status(): AvailabilityStatus;
}

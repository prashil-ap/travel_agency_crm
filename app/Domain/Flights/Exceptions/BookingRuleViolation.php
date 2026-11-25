<?php

namespace App\Domain\Flights\Exceptions;

use DomainException;

/** A booking/ticket business rule was broken; the message is safe to show to the user. */
class BookingRuleViolation extends DomainException {}

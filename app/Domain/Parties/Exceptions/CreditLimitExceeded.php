<?php

namespace App\Domain\Parties\Exceptions;

use DomainException;

/** A charge would exceed the customer's credit limit, or the account is on hold / blocked. */
class CreditLimitExceeded extends DomainException {}

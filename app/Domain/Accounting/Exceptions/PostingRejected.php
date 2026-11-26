<?php

namespace App\Domain\Accounting\Exceptions;

use DomainException;

/** The journal entry breaks an accounting rule (unbalanced, closed period, invalid account...). */
class PostingRejected extends DomainException {}

<?php

namespace Modules\Vendor\Exceptions;

use RuntimeException;

/**
 * Thrown when anything tries to mutate a booked wallet entry.
 *
 * The wallet ledger is append-only: corrections are made by writing a new
 * compensating entry, never by editing or deleting history.
 */
class ImmutableLedgerEntryException extends RuntimeException
{
}

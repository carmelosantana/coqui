<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Contract;

/**
 * Lifecycle status of a stored turn row (the turn.json status enum).
 */
enum TurnStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}

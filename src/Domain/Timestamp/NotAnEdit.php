<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Timestamp;

/**
 * A property whose change is not an edit of the record, such as a counter of visits.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class NotAnEdit
{
}

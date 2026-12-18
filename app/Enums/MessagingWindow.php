<?php

namespace App\Enums;

enum MessagingWindow: string
{
    /** Within 24 hours of the last customer message: any reply is allowed. */
    case Standard = 'standard';

    /** Between 24 hours and 7 days: only a human reply marked with the Human Agent tag. */
    case HumanAgent = 'human_agent';

    /** Instagram does not accept messages until the customer writes again. */
    case Closed = 'closed';
}

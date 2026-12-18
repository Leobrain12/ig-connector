<?php

namespace App\Enums;

enum MessageStatus: string
{
    /** Stored, not yet handed over to the other side. */
    case Pending = 'pending';

    /** Accepted by the other side (Bitrix24 for inbound and echo, Instagram for operator replies). */
    case Delivered = 'delivered';

    case Failed = 'failed';
}

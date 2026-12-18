<?php

namespace App\Enums;

enum MessageSource: string
{
    /** Written by the Instagram user. */
    case Customer = 'customer';

    /** Written by an operator in the Bitrix24 open-line chat. */
    case Bitrix = 'bitrix';

    /** Written by the business outside of this connector (Instagram app, another tool). */
    case InstagramApp = 'instagram_app';
}

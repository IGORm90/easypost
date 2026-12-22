<?php

namespace App\Enums;

/**
 * Where a piece of feedback stands for the platform operator. Set by hand
 * from the admin screen, in either direction: there is no reply inside the
 * product, so "handled" only means the operator has dealt with it.
 */
enum FeedbackStatus: string
{
    case NEW = 'NEW';
    case HANDLED = 'HANDLED';
}

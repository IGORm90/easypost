<?php

namespace App\Enums;

/**
 * Whose a preference is. `USER` follows the person into every organization;
 * `ORGANIZATION` belongs to the person inside one organization (the same
 * human picks different channels in different workspaces).
 */
enum PreferenceScope: string
{
    case USER = 'user';
    case ORGANIZATION = 'organization';
}

<?php

namespace App\Services\Integrations\Exceptions;

use RuntimeException;

/**
 * A selection exists but belongs to another user, organization or
 * provider than the request presenting it. `IntegrationController` maps it
 * to a 403.
 */
class ChannelSelectionForbiddenException extends RuntimeException {}

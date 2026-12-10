<?php

namespace App\Services\Integrations\Exceptions;

use RuntimeException;

/**
 * The selection id presented to `POST /api/integrations/{provider}/select`
 * is unknown, expired or already used. `IntegrationController` maps it to
 * a 410 so the SPA can tell "start the connection again" apart from a bad
 * request.
 */
class ChannelSelectionExpiredException extends RuntimeException {}

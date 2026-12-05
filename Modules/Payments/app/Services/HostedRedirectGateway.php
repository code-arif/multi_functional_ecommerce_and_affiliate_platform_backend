<?php

namespace Modules\Payments\Services;

/**
 * Marker for online gateways that collect payment on a hosted provider page
 * and therefore return a redirect URL instead of charging inline.
 */
interface HostedRedirectGateway
{
}

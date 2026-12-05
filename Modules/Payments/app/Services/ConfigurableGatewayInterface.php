<?php

namespace Modules\Payments\Services;

use Modules\Payments\Models\PaymentGateway;

/**
 * A gateway driver that needs its admin-configured row (credentials, mode)
 * before it can talk to the provider.
 */
interface ConfigurableGatewayInterface
{
    public function configure(PaymentGateway $gateway): void;
}

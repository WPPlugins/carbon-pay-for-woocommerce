<?php

namespace Carbon\Pay;

use WC_Order;

/**
 * Gateway identifiers, kept apart from Gateway\Gateway so code that only needs the id does not
 * load WC_Payment_Gateway.
 */
final class GatewayId
{
    public const ID = 'WC_Carbon_Pay';

    public static function owns(WC_Order $order): bool
    {
        return $order->get_payment_method() === self::ID;
    }
}

<?php

namespace App\Events;

use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** 仅指定法币渠道的订单发送源网站建单提醒。 */
class DesignatedOrderCreated
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly Order $order,
    ) {}

    public static function shouldNotify(Order $order): bool
    {
        return $order->payment_type === 'fiat' && filled($order->designated_payment_method_key);
    }
}

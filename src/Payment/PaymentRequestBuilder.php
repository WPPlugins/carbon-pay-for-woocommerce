<?php

namespace Carbon\Pay\Payment;

use Carbon\Pay\Support\Money;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;

/**
 * Builds the body of POST /v1/cpg/payments (CreateOnlineValidator) from a WooCommerce order.
 *
 * Carbon takes price, discount and tax per unit, in whole Rials. Lines are first computed as line
 * totals, made to add up to the invoice amount, and only then split into units, so the items always
 * sum to exactly `invoice_amount`.
 */
final class PaymentRequestBuilder
{
    public function build(WC_Order $order, string $callbackUrl, string $mobile, string $nationalCode): array
    {
        $amount = Money::toRial((string) $order->get_currency(), $order->get_total());

        $items = [];
        foreach ($this->balance($this->lines($order), $amount) as $line) {
            foreach (self::rows($line) as $row) {
                $items[] = $row;
            }
        }

        return [
            'callback_url' => $callbackUrl,
            'invoice_reference' => (string) $order->get_order_number(),
            'invoice_date' => (string) $order->get_date_created(),
            'invoice_amount' => $amount,
            'payer_first_name' => trim((string) $order->get_billing_first_name()),
            'payer_last_name' => trim((string) $order->get_billing_last_name()),
            'payer_national_code' => $nationalCode,
            'payer_mobile' => $mobile,
            'description' => 'پرداخت سفارش #' . $order->get_order_number(),
            'items' => $items,
        ];
    }

    /**
     * Order lines with price, discount and tax as line totals in Rial.
     *
     * @return array<int, array{reference: string, name: string, quantity: int, price: int, discount: int, tax: int, is_product: bool}>
     */
    private function lines(WC_Order $order): array
    {
        $currency = (string) $order->get_currency();
        $lines = [];

        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $price = Money::toRial($currency, max(0.0, (float) $item->get_subtotal()));
            $total = Money::toRial($currency, max(0.0, (float) $item->get_total()));
            $lines[] = self::line(
                (string) $item->get_product_id(),
                (string) $item->get_name(),
                max(1, (int) $item->get_quantity()),
                max($price, $total),
                max(0, $price - $total),
                Money::toRial($currency, max(0.0, (float) $item->get_total_tax())),
                true
            );
        }

        // Carbon rejects negative prices, so negative fees reach it as a discount (see balance()).
        foreach ($order->get_items('fee') as $fee) {
            if ($fee instanceof WC_Order_Item_Fee && (float) $fee->get_total() > 0) {
                $lines[] = self::line(
                    'FEE-' . $fee->get_id(),
                    (string) $fee->get_name(),
                    1,
                    Money::toRial($currency, $fee->get_total()),
                    0,
                    Money::toRial($currency, max(0.0, (float) $fee->get_total_tax())),
                    false
                );
            }
        }

        if ((float) $order->get_shipping_total() > 0) {
            $lines[] = self::line(
                'SEND-COST',
                'هزینه ارسال',
                1,
                Money::toRial($currency, $order->get_shipping_total()),
                0,
                Money::toRial($currency, max(0.0, (float) $order->get_shipping_tax())),
                false
            );
        }

        return $lines;
    }

    /**
     * Closes the gap between the lines and the order total: negative fees, gift cards, and the rounding
     * WooCommerce applies to the order total but not to its lines.
     */
    private function balance(array $lines, int $amount): array
    {
        $gap = $amount - array_sum(array_map([self::class, 'net'], $lines));

        if ($gap > 0) {
            $lines[] = self::line('ADJUSTMENT', 'سایر مبالغ', 1, $gap, 0, 0, false);

            return $lines;
        }

        // Discount the largest lines first, so as few lines as possible change.
        $order = array_keys($lines);
        usort($order, static function ($a, $b) use ($lines) {
            return self::net($lines[$b]) <=> self::net($lines[$a]) ?: $a <=> $b;
        });
        foreach ($order as $i) {
            $cut = min(-$gap, self::net($lines[$i]));
            $lines[$i]['discount'] += $cut;
            $gap += $cut;
        }

        return $lines;
    }

    /**
     * One row per group of units with the same amounts. Usually that is the whole line; when an amount
     * does not divide evenly, some units carry one Rial more and get a row of their own.
     */
    private static function rows(array $line): array
    {
        $quantity = $line['quantity'];
        [$price, $morePrice] = Money::split($line['price'], $quantity);
        [$discount, $moreDiscount] = Money::split($line['discount'], $quantity);
        [$tax, $moreTax] = Money::split($line['tax'], $quantity);

        $ends = array_unique([$morePrice, $moreDiscount, $moreTax, $quantity]);
        sort($ends);

        $rows = [];
        $start = 0;
        foreach ($ends as $end) {
            if ($end === $start) {
                continue;
            }
            $rows[] = [
                'reference' => $line['reference'],
                'name' => $line['name'],
                'quantity' => $end - $start,
                'unit_price' => $price + ($start < $morePrice ? 1 : 0),
                'unit_discount' => $discount + ($start < $moreDiscount ? 1 : 0),
                'unit_tax_amount' => $tax + ($start < $moreTax ? 1 : 0),
                'is_product' => $line['is_product'],
            ];
            $start = $end;
        }

        return $rows;
    }

    private static function net(array $line): int
    {
        return $line['price'] - $line['discount'] + $line['tax'];
    }

    private static function line(string $reference, string $name, int $quantity, int $price, int $discount, int $tax, bool $isProduct): array
    {
        return [
            'reference' => $reference,
            'name' => $name,
            'quantity' => $quantity,
            'price' => $price,
            'discount' => $discount,
            'tax' => $tax,
            'is_product' => $isProduct,
        ];
    }
}

<?php

declare(strict_types=1);

namespace StripePayment\Service;

use StripePayment\StripePayment;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentPartQuery;

/**
 * What Stripe is asked to charge for an order: the balance left once the instant means of the shop (a credit note, a
 * gift card) have paid their part, the total of the order when it has no part. Every amount sent to Stripe for an
 * order comes from here, never from Order::getTotalAmount(): the core refuses the combination of parts with a module
 * that does not charge this figure (Thelia\Module\BalanceChargingPaymentModuleInterface).
 */
final readonly class ChargedAmount
{
    /**
     * The currencies Stripe counts in whole units (https://docs.stripe.com/currencies) and in thousandths, every
     * other one in hundredths. Stripe's own list, not ISO 4217: ISK and UGX have no decimal, yet Stripe takes them
     * in hundredths.
     */
    private const array ZERO_DECIMAL_CURRENCIES = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const array THREE_DECIMAL_CURRENCIES = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];
    private const array WHOLE_UNITS_IN_HUNDREDTHS = ['ISK', 'UGX'];

    public function __construct(private EventDispatcherInterface $dispatcher)
    {
    }

    /**
     * Decimal string of six decimals, the answer of AbstractPaymentModule::getAmountToCharge().
     */
    public function of(Order $order): string
    {
        $module = new StripePayment();
        $module->setDispatcher($this->dispatcher);

        return $module->getAmountToCharge($order);
    }

    /**
     * The amount as the Stripe API takes it: an integer, in the smallest unit of the currency.
     */
    public function forStripe(Order $order): int
    {
        $amount = (float) $this->of($order);
        $currency = strtoupper((string) $order->getCurrency()?->getCode());

        return match (true) {
            \in_array($currency, self::ZERO_DECIMAL_CURRENCIES, true) => (int) round($amount),
            // In thousandths, rounded to the hundredth as the totals of the shop are.
            \in_array($currency, self::THREE_DECIMAL_CURRENCIES, true) => (int) round($amount * 100) * 10,
            \in_array($currency, self::WHOLE_UNITS_IN_HUNDREDTHS, true) => (int) round($amount) * 100,
            default => (int) round($amount * 100),
        };
    }

    /**
     * Whether an instant means of the shop pays a part of the order.
     */
    public function isPaidInParts(Order $order): bool
    {
        return OrderPaymentPartQuery::create()->filterByOrderId($order->getId())->exists();
    }
}

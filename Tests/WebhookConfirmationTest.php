<?php

declare(strict_types=1);

namespace StripePayment\Tests;

require_once __DIR__.'/PaymentPartsFixtures.php';

use PHPUnit\Framework\Attributes\DataProvider;
use StripePayment\Controller\StripeWebHooksController;
use StripePayment\StripePayment;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentPartQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * Stripe confirming a payment names the module as the source of the paid status: the core settles the part a provider
 * holds on an order paid in several parts only when that provider says it charged it. The webhook is signed here the
 * way Stripe signs it; nothing calls Stripe.
 *
 * Run from the root of the Thelia project the module is installed in, against a disposable database (see bootstrap.php).
 */
final class WebhookConfirmationTest extends IntegrationTestCase
{
    use PaymentPartsFixtures;

    private const string SECURE_URL = 'secure-url-of-the-test';
    private const string SIGNING_SECRET = 'whsec_signing_secret_of_the_test';

    public function testACompletedCheckoutSessionTurnsTheOrderPaidInTheNameOfTheModule(): void
    {
        $order = $this->orderOf100();
        $this->payInParts($order, '30.000000', '70.000000');
        $confirmation = null;
        $this->dispatcher()->addListener(TheliaEvents::ORDER_UPDATE_STATUS, static function (OrderEvent $event) use (&$confirmation): void {
            $confirmation = $event;
            $event->stopPropagation();
        }, 1024);

        $response = $this->receive($this->completedCheckoutSessionOf($order));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertInstanceOf(OrderEvent::class, $confirmation);
        self::assertSame($order->getId(), $confirmation->getOrder()->getId());
        self::assertSame((int) OrderStatusQuery::getPaidStatus()->getId(), (int) $confirmation->getStatus());
        self::assertSame('StripePayment', $confirmation->getSourceModuleCode());
    }

    /**
     * Nothing stops the event here: the core turns the order paid and settles the part Stripe holds.
     */
    public function testACompletedCheckoutSessionPaysTheOrderAndSettlesThePartOfStripe(): void
    {
        $order = $this->orderOf100();
        $this->payInParts($order, '30.000000', '70.000000');

        $response = $this->receive($this->completedCheckoutSessionOf($order));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue(OrderQuery::create()->findPk($order->getId())?->isPaid(false));
        self::assertSame('settled', $this->stateOfThePartOfStripe($order));
    }

    /**
     * A cancellation gave back the credit note: the core refuses to turn the order paid, but Stripe did charge the
     * balance. Its part is settled, which is what the back office reads to give the money back, only because the
     * confirmation names the module.
     */
    public function testAConfirmationArrivingAfterACancellationStillRecordsWhatStripeCharged(): void
    {
        $order = $this->orderOf100();
        $this->payInPartsThenRelease($order, '30.000000', '70.000000');

        $this->receive($this->completedCheckoutSessionOf($order));

        self::assertFalse(OrderQuery::create()->findPk($order->getId())?->isPaid(false));
        self::assertSame('settled', $this->stateOfThePartOfStripe($order));
    }

    /**
     * A SEPA direct debit: the buyer accepted the mandate, the money arrives, or not, days later.
     */
    public function testACompletedCheckoutSessionNotPaidYetLeavesTheOrderUnpaidUntilStripeSaysThePaymentSucceeded(): void
    {
        $order = $this->orderOf100();

        $completed = $this->receive($this->checkoutSessionOf($order, 'checkout.session.completed', 'unpaid'));

        self::assertSame(Response::HTTP_OK, $completed->getStatusCode(), (string) $completed->getContent());
        self::assertTrue($this->reread($order)->isNotPaid());

        $succeeded = $this->receive($this->checkoutSessionOf($order, 'checkout.session.async_payment_succeeded', 'paid'));

        self::assertSame(Response::HTTP_OK, $succeeded->getStatusCode(), (string) $succeeded->getContent());
        self::assertTrue($this->reread($order)->isPaid());
    }

    public function testAPaymentThatFailsAfterTheCheckoutSessionCancelsTheOrder(): void
    {
        $order = $this->orderOf100();
        $this->receive($this->checkoutSessionOf($order, 'checkout.session.completed', 'unpaid'));

        $response = $this->receive($this->checkoutSessionOf($order, 'checkout.session.async_payment_failed', 'unpaid'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue($this->reread($order)->isCancelled());
    }

    public function testAPaymentThatFailsLeavesAnOrderPaidMeanwhileAsItIs(): void
    {
        $order = $this->orderOf100();
        $this->receive($this->checkoutSessionOf($order, 'checkout.session.completed', 'paid'));

        $response = $this->receive($this->checkoutSessionOf($order, 'checkout.session.async_payment_failed', 'unpaid'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue($this->reread($order)->isPaid());
    }

    /**
     * Stripe sends the events of a payment together, delivers them in any order, and may deliver one twice.
     *
     * @param list<string> $deliveries
     */
    #[DataProvider('deliveriesOfAPaidSession')]
    public function testTheOrderOfACheckoutSessionIsPaidOnceAndKeepsItsPaymentIntent(array $deliveries): void
    {
        $order = $this->orderOf100();
        $payments = 0;
        $this->dispatcher()->addListener(TheliaEvents::ORDER_UPDATE_STATUS, static function () use (&$payments): void {
            ++$payments;
        }, 1024);
        $events = [
            'refused' => $this->paymentIntentOf($order, 'payment_intent.payment_failed'),
            'succeeded' => $this->paymentIntentOf($order, 'payment_intent.succeeded'),
            'completed' => $this->checkoutSessionOf($order, 'checkout.session.completed', 'paid', 'pi_of_the_session'),
        ];

        foreach ($deliveries as $delivery) {
            $response = $this->receive($events[$delivery]);

            self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $delivery.': '.$response->getContent());
            self::assertFalse($this->reread($order)->isCancelled(), $delivery);
        }

        self::assertTrue($this->reread($order)->isPaid());
        self::assertSame('pi_of_the_session', $this->reread($order)->getTransactionRef());
        self::assertSame(1, $payments);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function deliveriesOfAPaidSession(): iterable
    {
        yield 'in the order of the payment' => [['succeeded', 'succeeded', 'completed', 'completed']];
        yield 'the session first' => [['completed', 'completed', 'succeeded', 'succeeded']];
        yield 'a first card refused' => [['refused', 'refused', 'succeeded', 'succeeded', 'completed', 'completed']];
        yield 'the refusal delivered last' => [['completed', 'completed', 'succeeded', 'succeeded', 'refused', 'refused']];
    }

    /**
     * Its PaymentIntent names no order: the refusal, answered 404 until the session was completed, is sent again.
     */
    public function testARefusalSentAgainNeverCancelsTheOrderOfASessionOpenedBeforeTheUpdate(): void
    {
        $order = $this->orderOf100();
        $refusal = $this->paymentIntentOf($order, 'payment_intent.payment_failed', []);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->receive($refusal)->getStatusCode());

        $this->receive($this->checkoutSessionOf($order, 'checkout.session.completed', 'unpaid', 'pi_of_the_session'));
        self::assertSame(Response::HTTP_OK, $this->receive($refusal)->getStatusCode());
        self::assertTrue($this->reread($order)->isNotPaid());

        $this->receive($this->checkoutSessionOf($order, 'checkout.session.async_payment_succeeded', 'paid', 'pi_of_the_session'));
        self::assertSame(Response::HTTP_OK, $this->receive($refusal)->getStatusCode());
        self::assertTrue($this->reread($order)->isPaid());
    }

    public function testAnOrderAlreadyPaidKeepsTheReferenceOfItsPayment(): void
    {
        $order = $this->orderOf100();
        $this->receive($this->checkoutSessionOf($order, 'checkout.session.completed', 'paid', 'pi_first'));
        $this->receive($this->checkoutSessionOf($order, 'checkout.session.completed', 'paid', 'pi_second'));

        self::assertSame('pi_first', $this->reread($order)->getTransactionRef());
    }

    public function testTheCheckoutSessionNamesItsOrderOnThePaymentIntentStripeWillCreate(): void
    {
        $order = $this->orderOf100();
        $module = new StripePayment();
        $module->setContainer(static::getContainer());
        $module->setRequest(static::getContainer()->get('request_stack')->getCurrentRequest());

        // Never the id of the order: it marks the PaymentIntent of the embedded payment form.
        self::assertSame(['metadata' => ['order_ref' => $order->getRef()]], $module->checkoutSessionPayload($order)['payment_intent_data'] ?? null);
    }

    private function reread(Order $order): Order
    {
        return OrderQuery::create()->findPk($order->getId()) ?? self::fail('The order is gone.');
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }

    private function stateOfThePartOfStripe(Order $order): ?string
    {
        return OrderPaymentPartQuery::create()->filterByOrderId($order->getId())->filterByIsPrimary(true)->findOne()?->getState();
    }

    /**
     * @return array<string, mixed>
     */
    private function completedCheckoutSessionOf(Order $order): array
    {
        return $this->checkoutSessionOf($order, 'checkout.session.completed', 'paid');
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutSessionOf(Order $order, string $type, string $paymentStatus, ?string $paymentIntentId = null): array
    {
        return [
            'id' => 'evt_test',
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => ['id' => 'cs_test', 'object' => 'checkout.session', 'client_reference_id' => $order->getRef(), 'payment_status' => $paymentStatus, 'payment_intent' => $paymentIntentId]],
        ];
    }

    /**
     * @param array<string, string>|null $metadata those of a Checkout session of the module by default
     *
     * @return array<string, mixed>
     */
    private function paymentIntentOf(Order $order, string $type, ?array $metadata = null): array
    {
        return [
            'id' => 'evt_test',
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => ['id' => 'pi_of_the_session', 'object' => 'payment_intent', 'metadata' => $metadata ?? ['order_ref' => $order->getRef()]]],
        ];
    }

    /**
     * @param array<string, mixed> $event
     */
    private function receive(array $event): Response
    {
        StripePayment::setConfigValue('secure_url', self::SECURE_URL);
        StripePayment::setConfigValue('webhooks_key', self::SIGNING_SECRET);
        StripePayment::setConfigValue(StripePayment::SECRET_KEY, 'sk_test_never_sent_anywhere');

        return (new StripeWebHooksController())->listenAction(self::SECURE_URL, $this->dispatcher(), $this->signedWebhook($event));
    }

    /**
     * @param array<string, mixed> $event
     */
    private function signedWebhook(array $event): Request
    {
        $payload = json_encode($event, \JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::SIGNING_SECRET);

        $request = Request::create('/module/StripePayment/stripe_webhook/'.self::SECURE_URL.'/listen', 'POST', [], [], [], [], $payload);
        $request->headers->set('stripe-signature', 't='.$timestamp.',v1='.$signature);

        return $request;
    }
}

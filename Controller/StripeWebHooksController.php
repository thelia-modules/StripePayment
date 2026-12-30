<?php

namespace StripePayment\Controller;

use Stripe\Checkout\Session;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Stripe;
use Stripe\Webhook;
use StripePayment\Classes\StripePaymentLog;
use StripePayment\Service\OrderConfirmation;
use StripePayment\StripePayment;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Controller\Front\BaseFrontController;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;

#[Route('/module/StripePayment/stripe_webhook', name: 'stripe_webhook')]
class StripeWebHooksController extends BaseFrontController
{
    #[Route('/{secure_url}/listen', name: '_listen', requirements: ['secure_url' => '.*'])]
    public function listenAction($secure_url, EventDispatcherInterface $dispatcher, Request $request)
    {
        if (hash_equals((string) StripePayment::getConfigValue('secure_url'), (string) $secure_url)) {
            try {
                Stripe::setApiKey(StripePayment::getConfigValue('secret_key'));

                // You can find your endpoint's secret in your webhook settings
                $endpointSecret = (string) (StripePayment::getConfigValue('webhooks_key') ?? '');

                // An empty signing secret is a secret anyone knows: the HMAC would be checked
                // against an empty key and a forged "checkout.session.completed" accepted.
                if ('' === $endpointSecret) {
                    return new Response('Webhook signing secret not configured', 400);
                }

                $payload = $request->getContent();
                // Lecture par l'objet Request plutot que par $_SERVER : un appel sans
                // en-tete de signature renvoie desormais 400 au lieu de provoquer une
                // ErrorException (« Undefined array key ») transformee en 500.
                $sigHeader = $request->headers->get('stripe-signature');

                if (null === $sigHeader) {
                    return new Response('Missing Stripe signature header', 400);
                }

                $event = Webhook::constructEvent(
                    $payload, $sigHeader, $endpointSecret
                );

                (new StripePaymentLog())->logText(
                    sprintf(
                        'Received webhook event %s: %s',
                        $event->type,
                        json_encode($event->toArray(), \JSON_UNESCAPED_UNICODE)
                    ),
                    StripePaymentLog::INFO
                );

                // Handle the event
                switch ($event->type) {
                    case 'checkout.session.completed':
                        /** @var Session $sessionCompleted */
                        $sessionCompleted = $event->data->object;
                        $this->handleSessionCompleted($sessionCompleted, $dispatcher);
                        break;
                    // The outcome of a payment method that confirms days later, such as a SEPA direct debit.
                    case 'checkout.session.async_payment_succeeded':
                        $this->setOrderToPaid($this->orderOfSession($event->data->object), $dispatcher);
                        break;
                    case 'checkout.session.async_payment_failed':
                        $this->handleSessionPaymentFailed($event->data->object, $dispatcher);
                        break;
                    // No waiting here: the order exists before its PaymentIntent, in both modes.
                    case 'payment_intent.succeeded':
                        // checkout.session.completed, or async_payment_succeeded, pays the order of a session:
                        // both arrive with this event, in any order.
                        if ($this->isOfACheckoutSession($event->data->object)) {
                            (new StripePaymentLog())->logText(
                                sprintf('PaymentIntent %s succeeded: its Checkout session pays the order.', $event->data->object->id),
                                StripePaymentLog::INFO
                            );
                            break;
                        }

                        $this->handlePaymentIntentSuccess($event->data->object->id, $dispatcher);
                        break;
                    case 'payment_intent.payment_failed':
                        // The payment form and the page of Stripe both keep the buyer after a refusal, to pay the
                        // same order again with the same PaymentIntent: the order is only cancelled when they give up.
                        if ($this->isOfThePaymentForm($event->data->object) || $this->isOfACheckoutSession($event->data->object)) {
                            (new StripePaymentLog())->logText(
                                sprintf('Payment attempt refused on PaymentIntent %s: the order is left to be paid again.', $event->data->object->id),
                                StripePaymentLog::INFO
                            );
                            break;
                        }

                        $this->handlePaymentIntentFail($event->data->object->id, $dispatcher);
                        break;
                    default:
                        (new StripePaymentLog())->logText(
                            sprintf('Unexpected webhook event type: %s', $event->type),
                            StripePaymentLog::WARNING
                        );

                        return new Response('Unexpected event type', 400);
                }

                return new Response('Success', 200);
            } catch (\UnexpectedValueException $e) {
                (new StripePaymentLog())->logText(
                    sprintf('Invalid webhook payload: %s', $e->getMessage()),
                    StripePaymentLog::ERROR
                );
                return new Response('Invalid payload', 400);
            } catch (SignatureVerificationException $e) {
                (new StripePaymentLog())->logText(
                    sprintf('Webhook signature verification failed: %s', $e->getMessage()),
                    StripePaymentLog::ERROR
                );
                return new Response($e->getMessage(), 400);
            } catch (\Exception $e) {
                (new StripePaymentLog())->logText(
                    sprintf('Unexpected webhook error: %s', $e->getMessage()),
                    StripePaymentLog::ERROR
                );
                return new Response($e->getMessage(), 404);
            }
        }

        return new Response('Bad request', 400);
    }

    protected function handleSessionCompleted(Session $sessionCompleted, EventDispatcherInterface $dispatcher)
    {
        $order = $this->orderOfSession($sessionCompleted);
        $this->rememberPaymentIntent($order, $sessionCompleted);

        // The buyer went through the session, the money has not arrived: Stripe says later whether it did.
        if (Session::PAYMENT_STATUS_UNPAID === ($sessionCompleted['payment_status'] ?? null)) {
            (new StripePaymentLog())->logText(
                sprintf('Order %s waits for the outcome of its payment: the Checkout session is completed, not paid yet.', $order->getRef()),
                StripePaymentLog::INFO
            );

            return;
        }

        $this->setOrderToPaid($order, $dispatcher);
    }

    /**
     * Stripe creates the PaymentIntent of a session after the session itself: this is the first time it is named.
     */
    private function rememberPaymentIntent(Order $order, Session $session): void
    {
        $paymentIntentId = $session['payment_intent'] ?? null;

        // A paid order keeps the reference of the payment that paid it.
        if (!\is_string($paymentIntentId) || '' === $paymentIntentId
            || ('' !== (string) $order->getTransactionRef() && $order->isPaid(false))
        ) {
            return;
        }

        $order->setTransactionRef($paymentIntentId)->save();
    }

    private function handleSessionPaymentFailed(Session $session, EventDispatcherInterface $dispatcher): void
    {
        $order = $this->orderOfSession($session);

        // Paid some other way meanwhile, or marked paid by the merchant: not for this failure to undo.
        if ($order->isPaid(false)) {
            (new StripePaymentLog())->logText(
                sprintf('The payment of the Checkout session of order %s failed, but the order is paid: check it.', $order->getRef()),
                StripePaymentLog::ERROR
            );

            return;
        }

        $this->setOrderToCanceled($order, $dispatcher);
    }

    private function orderOfSession(Session $session): Order
    {
        return OrderQuery::create()->findOneByRef($session->client_reference_id)
            ?? throw new \Exception("Order with reference $session->client_reference_id not found");
    }

    protected function handlePaymentIntentSuccess($paymentId, EventDispatcherInterface $dispatcher)
    {
        $order = OrderQuery::create()
            ->findOneByTransactionRef($paymentId);

        if (null === $order) {
            throw new \Exception("Order with transaction ref $paymentId not found");
        }

        $this->setOrderToPaid($order, $dispatcher);
    }

    protected function handlePaymentIntentFail($paymentId, EventDispatcherInterface $dispatcher)
    {
        $order = OrderQuery::create()
            ->findOneByTransactionRef($paymentId);

        if (null === $order) {
            throw new \Exception("Order with transaction ref $paymentId not found");
        }

        // A Checkout session opened before its PaymentIntent named the order. The buyer may have paid since with
        // another card, and Stripe sends a refusal again for days: it cancels nothing.
        (new StripePaymentLog())->logText(
            sprintf('Payment attempt refused on PaymentIntent %s of order %s: the order is left as it is.', $paymentId, $order->getRef()),
            StripePaymentLog::INFO
        );
    }

    /**
     * Only the PaymentIntent the module creates for the payment form carries the id of its order; the one of a
     * Checkout session is created by Stripe, with the reference of the order alone.
     */
    private function isOfThePaymentForm(object $paymentIntent): bool
    {
        return '' !== (string) ($paymentIntent->metadata['order_id'] ?? '');
    }

    private function isOfACheckoutSession(object $paymentIntent): bool
    {
        return !$this->isOfThePaymentForm($paymentIntent) && '' !== (string) ($paymentIntent->metadata['order_ref'] ?? '');
    }

    protected function setOrderToPaid($order, EventDispatcherInterface $dispatcher)
    {
        (new OrderConfirmation($dispatcher))->paid($order);
    }

    protected function setOrderToCanceled($order, EventDispatcherInterface $dispatcher)
    {
        $canceledStatusId = OrderStatusQuery::create()
            ->filterByCode('canceled')
            ->select('ID')
            ->findOne();

        $event = new OrderEvent($order);
        $event->setStatus($canceledStatusId);
        $dispatcher->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);
    }
}

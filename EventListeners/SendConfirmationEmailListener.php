<?php

namespace StripePayment\EventListeners;

use StripePayment\StripePayment;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\ParserInterface;
use Thelia\Log\Tlog;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderStatusQuery;

class SendConfirmationEmailListener implements EventSubscriberInterface
{
    /**
     * @var MailerFactory
     */
    protected $mailer;
    /**
     * @var ParserInterface
     */
    protected $parser;

    /**
     * @var EventDispatcherInterface
     */
    protected $eventDispatcher;

    public function __construct(ParserInterface $parser, MailerFactory $mailer, EventDispatcherInterface $eventDispatcher)
    {
        $this->parser = $parser;
        $this->mailer = $mailer;
        $this->eventDispatcher = $eventDispatcher;
    }

    /**
     * @return MailerFactory
     */
    public function getMailer()
    {
        return $this->mailer;
    }

    public function updateOrderStatus(OrderEvent $event)
    {
        $stripe = new StripePayment();

        if ($event->getOrder()->isPaid() && !$this->wasAlreadyPaid($event) && $stripe->isPaymentModuleFor($event->getOrder())) {
            $this->eventDispatcher->dispatch($event, TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL);
            $this->eventDispatcher->dispatch($event, TheliaEvents::ORDER_SEND_NOTIFICATION_EMAIL);
        }
    }

    /**
     * Whether the order was paid before this change: a parcel leaving or a preparation starting moves an
     * order between statuses that all stand for a paid one, and the payment was confirmed on the first.
     */
    private function wasAlreadyPaid(OrderEvent $event): bool
    {
        $previousStatusId = $event->getPreviousStatusId();

        return null !== $previousStatusId
            && true === OrderStatusQuery::create()->findPk($previousStatusId)?->isPaid(false);
    }

    public function cancelOrderConfirmationEmail(OrderEvent $event)
    {
        $stripe = new StripePayment();

        if ($stripe->isPaymentModuleFor($event->getOrder()) && !$event->getOrder()->isPaid()) {
            $event->stopPropagation();
        }
    }

    public static function getSubscribedEvents()
    {
        return array(
            // After the core (Thelia\Action\Order, 128) has written the new status: isPaid() reads it.
            TheliaEvents::ORDER_UPDATE_STATUS => array("updateOrderStatus", 126),
            TheliaEvents::ORDER_SEND_NOTIFICATION_EMAIL => array("cancelOrderConfirmationEmail", 150),
            TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL => array("cancelOrderConfirmationEmail", 150)
        );
    }

}
<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;

/**
 * Разбирает очередь внутри веб-запроса, когда постоянного процесса messenger:consume нет.
 * Это тот же Worker, поэтому повторы и список неудачных работают одинаково.
 * Параллельные запуски безопасны: строка очереди блокируется (SKIP LOCKED).
 */
class QueueRunner
{
    public function __construct(
        #[Autowire(service: 'messenger.transport.webhooks')] private ReceiverInterface $receiver,
        private MessageBusInterface $bus,
        #[Autowire(service: 'event_dispatcher')] private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    /** Работает, пока очередь не опустеет или не выйдет время. Возвращает число обработанных сообщений. */
    public function drain(int $seconds): int
    {
        $deadline = microtime(true) + $seconds;
        $count = 0;
        $tick = static function () use (&$count): void { ++$count; };
        $stop = static function (WorkerRunningEvent $event) use ($deadline): void {
            if ($event->isWorkerIdle() || microtime(true) >= $deadline) {
                $event->getWorker()->stop();
            }
        };
        $this->dispatcher->addListener(WorkerRunningEvent::class, $stop);
        $this->dispatcher->addListener(WorkerMessageHandledEvent::class, $tick);
        $this->dispatcher->addListener(WorkerMessageFailedEvent::class, $tick);
        try {
            (new Worker(['webhooks' => $this->receiver], $this->bus, $this->dispatcher, $this->logger))->run(['sleep' => 0]);
        } finally {
            $this->dispatcher->removeListener(WorkerRunningEvent::class, $stop);
            $this->dispatcher->removeListener(WorkerMessageHandledEvent::class, $tick);
            $this->dispatcher->removeListener(WorkerMessageFailedEvent::class, $tick);
        }

        return $count;
    }
}

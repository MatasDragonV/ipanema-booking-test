<?php

namespace App\EventListener;

use App\Service\QueueRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/** PHP-FPM уже отдал страницу посетителю, поэтому отправка webhook его не задерживает. */
#[AsEventListener]
class DrainQueueAfterResponse
{
    public function __construct(
        private QueueRunner $queue,
        private LoggerInterface $logger,
        #[Autowire(env: 'bool:WEB_WORKER')] private bool $enabled,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        // Только запросы, которые могли создать событие. Прием webhook не в счет, иначе процессы вызывали бы друг друга
        if (!$this->enabled || !$event->getRequest()->isMethod('POST') || 'demo_receiver' === $event->getRequest()->attributes->get('_route') || !\function_exists('fastcgi_finish_request')) {
            return;
        }
        try {
            $this->queue->drain(10);
        } catch (\Throwable $e) {
            $this->logger->error('Очередь webhook не разобрана, сообщения ждут следующего запуска', ['exception' => $e]);
        }
    }
}

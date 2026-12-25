<?php

namespace App\Controller;

use App\Service\QueueRunner;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Точка для планировщика: повторные отправки и все, что не ушло сразу. */
class WorkerController extends BaseController
{
    #[Route('/worker/{token}', name: 'worker', methods: 'GET')]
    public function __invoke(string $token, QueueRunner $queue, #[Autowire(env: 'CRON_TOKEN')] string $expected): Response
    {
        if ('' === $expected || !hash_equals($expected, $token)) {
            throw $this->createNotFoundException();
        }

        return new Response('Обработано: '.$queue->drain(20)."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}

<?php

namespace App\Controller;

use App\Entity\Calendar;
use App\Entity\WebhookDelivery;
use App\Entity\WebhookReceipt;
use App\Enum\DeliveryStatus;
use App\Service\WebhookPublisher;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

class IntegrationController extends BaseController
{
    public function __construct(private EntityManagerInterface $em, private WebhookPublisher $webhooks)
    {
    }

    #[Route('/admin/integration', name: 'integration', methods: ['GET', 'POST'])]
    public function settings(Request $request): Response
    {
        $calendar = $this->calendar();
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $url = trim($request->request->getString('url'));
            $valid = '' === $url || (filter_var($url, \FILTER_VALIDATE_URL) && \in_array(parse_url($url, \PHP_URL_SCHEME), ['http', 'https'], true) && \strlen($url) <= 500);
            if ($valid) {
                $calendar->setWebhookUrl($url ?: null);
                $this->em->flush();
            }
            $this->addFlash($valid ? 'success' : 'danger', $valid ? 'Адрес сохранен.' : 'Адрес должен начинаться с http:// или https://.');

            return $this->redirectToRoute('integration');
        }

        return $this->render('admin/integration.html.twig', [
            'calendar' => $calendar,
            'deliveries' => $this->em->getRepository(WebhookDelivery::class)->findBy(['calendar' => $calendar], ['createdAt' => 'DESC', 'id' => 'DESC'], 50),
        ]);
    }

    #[Route('/admin/integration/test', name: 'integration_test', methods: 'POST')]
    public function test(Request $request): Response
    {
        $this->checkCsrf($request);
        if (!$this->calendar()->getCode()) {
            $this->addFlash('warning', 'Сначала сохраните расписание.');
        } else {
            $this->webhooks->test($this->calendar());
            $this->addFlash('success', 'Тестовое событие поставлено в очередь.');
        }

        return $this->redirectToRoute('integration');
    }

    #[Route('/admin/integration/{id}/resend', name: 'integration_resend', requirements: ['id' => Requirement::UUID], methods: 'POST')]
    public function resend(WebhookDelivery $delivery, Request $request): Response
    {
        $this->checkCsrf($request);
        if ($delivery->getCalendar()->getId() !== $this->calendar()->getId()) {
            throw $this->createNotFoundException();
        }
        if (DeliveryStatus::Failed === $delivery->getStatus()) {
            $this->webhooks->resend($delivery);
            $this->addFlash('success', 'Событие отправляется повторно.');
        }

        return $this->redirectToRoute('integration');
    }

    /** Глазами внешней системы: карточки, собранные только из принятых webhook. */
    #[Route('/admin/crm', name: 'demo_crm', methods: 'GET')]
    public function crm(): Response
    {
        $receipts = $this->calendar()->getCode()
            ? $this->em->getRepository(WebhookReceipt::class)->findBy(['calendarCode' => $this->calendar()->getCode()], ['receivedAt' => 'DESC', 'eventId' => 'DESC'], 200)
            : [];
        $deals = [];
        foreach ($receipts as $r) { // от новых к старым: первое событие по записи самое свежее
            $data = $r->getData();
            if ($id = $data['booking']['id'] ?? null) {
                $deals[$id] ??= $data;
            }
        }

        return $this->render('admin/crm.html.twig', ['calendar' => $this->calendar(), 'receipts' => $receipts, 'deals' => $deals]);
    }

    /** Локальная имитация внешней системы: проверяет подпись, повторы отбрасывает по event_id. */
    #[Route('/demo/crm/webhook', name: 'demo_receiver', methods: 'POST')]
    public function receive(Request $request): JsonResponse
    {
        $body = $request->getContent();
        $data = json_decode($body, true);
        $code = \is_array($data) && \is_array($data['calendar'] ?? null) ? ($data['calendar']['code'] ?? null) : null;
        if (!\is_string($code) || !\is_string($data['event_id'] ?? null) || !\is_string($data['event'] ?? null)) {
            return new JsonResponse(['error' => 'bad payload'], 400);
        }
        $calendar = $this->em->getRepository(Calendar::class)->findOneBy(['code' => $code]);
        if (!$calendar || !hash_equals('sha256='.hash_hmac('sha256', $body, $calendar->getWebhookSecret()), $request->headers->get('X-Signature', ''))) {
            return new JsonResponse(['error' => 'bad signature'], 401);
        }
        $new = $this->em->getConnection()->executeStatement(
            'INSERT INTO webhook_receipts (event_id, calendar_code, event, body, received_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT (event_id) DO NOTHING',
            [$data['event_id'], $code, $data['event'], $body, new \DateTimeImmutable()], [4 => Types::DATETIMETZ_IMMUTABLE],
        );

        return new JsonResponse(['status' => $new ? 'accepted' : 'duplicate']);
    }
}

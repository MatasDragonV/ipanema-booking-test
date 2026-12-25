<?php

namespace App\Controller;

use App\Entity\Calendar;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

abstract class BaseController extends AbstractController
{
    protected function user(): ?User
    {
        $user = $this->getUser();

        return $user instanceof User ? $user : null;
    }

    protected function calendar(): Calendar
    {
        return $this->user()?->getCalendar() ?? throw $this->createAccessDeniedException();
    }

    protected function checkCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid('app', $request->request->getString('_token'))) {
            // HTTP-исключение, а не AccessDenied: иначе firewall молча увел бы гостя на страницу входа
            throw new AccessDeniedHttpException('Форма устарела. Обновите страницу и повторите.');
        }
    }
}

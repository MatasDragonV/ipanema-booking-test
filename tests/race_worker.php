<?php

// Один «клиент» для теста гонки: ждет общего старта и пытается записаться.
use App\Entity\Calendar;
use App\Entity\User;
use App\Exception\BookingException;
use App\Kernel;
use App\Service\BookingService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
[, $calendarId, $userId, $at, $go] = $argv;
$kernel = new Kernel('test', false);
$kernel->boot();
$c = $kernel->getContainer()->get('test.service_container');
$em = $c->get(EntityManagerInterface::class);
$calendar = $em->find(Calendar::class, (int) $calendarId);
$user = $em->find(User::class, (int) $userId);
$service = $c->get(BookingService::class);
time_sleep_until(max((float) $go, microtime(true) + 0.001));
try {
    $service->book($calendar, $user, new DateTimeImmutable($at), 'Гонка', $userId);
    echo 'ok';
} catch (BookingException) {
    echo 'full';
}

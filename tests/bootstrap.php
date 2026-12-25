<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

passthru('php '.escapeshellarg(dirname(__DIR__).'/bin/console').' doctrine:migrations:migrate -n -q --env=test', $code);
if ($code) {
    exit("Не удалось подготовить тестовую базу booking_test\n");
}

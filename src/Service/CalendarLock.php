<?php

namespace App\Service;

use App\Entity\Calendar;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Все изменения записей и расписания одного календаря идут строго по очереди:
 * первая транзакция берет блокировку строки календаря, остальные ждут ее завершения.
 * Разные календари друг друга не задерживают.
 */
class CalendarLock
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(Calendar $calendar, callable $work): mixed
    {
        $db = $this->em->getConnection();
        $db->beginTransaction();
        try {
            $db->executeQuery('SELECT id FROM calendars WHERE id = ? FOR UPDATE', [$calendar->getId()]);
            $result = $work();
            $this->em->flush();
            $db->commit();

            return $result;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
}

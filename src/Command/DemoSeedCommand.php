<?php

namespace App\Command;

use App\Entity\Calendar;
use App\Service\Availability;
use App\Service\BookingService;
use App\Service\ScheduleService;
use App\Service\UserDirectory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:demo:seed', 'Создает два демонстрационных календаря с записями')]
class DemoSeedCommand extends Command
{
    public function __construct(private EntityManagerInterface $em, private UserDirectory $users, private ScheduleService $schedule, private BookingService $bookings, private Availability $availability)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($this->users->find('+79990000001')?->getCalendar()) {
            $io->warning('Демо-данные уже созданы.');

            return Command::SUCCESS;
        }
        $solo = static fn (int $d, string $s, string $e, ?string $t) => ['weekday' => $d, 'start' => $s, 'end' => $e, 'format' => 'individual', 'title' => $t];
        $group = static fn (int $d, string $s, string $e, int $c, string $t) => ['weekday' => $d, 'start' => $s, 'end' => $e, 'format' => 'group', 'capacity' => $c, 'title' => $t];

        $dance = $barber = [];
        foreach (range(1, 6) as $d) {
            $dance[] = $solo($d, '10:00', '14:00', 'Урок с тренером');
            $dance[] = $group($d, '18:00', '20:00', 5, $d % 2 ? 'Латина, начинающие' : 'Растяжка');
            $barber[] = $solo($d, '11:00', '19:00', null);
        }
        $a = $this->calendar('+79990000001', 'Анна', 'Белова', 'Студия «Ритм»', $dance);
        $b = $this->calendar('+79990000002', 'Игорь', 'Лавров', 'Барбершоп «Север»', $barber);

        $people = [['+79990000011', 'Мария', 'Котова'], ['+79990000012', 'Денис', 'Рябов'], ['+79990000013', 'Ольга', 'Сомова'], ['+79990000014', 'Павел', 'Зимин'], ['+79990000015', 'Вера', 'Лис']];
        $slots = array_values(array_filter(array_merge(...array_values($this->availability->window($a->getId()))), static fn ($s) => $s->isBookable()));
        $groups = array_values(array_filter($slots, static fn ($s) => $s->capacity > 1));
        $solos = array_values(array_filter($slots, static fn ($s) => 1 === $s->capacity));
        foreach ($people as $i => [$phone, $first, $last]) {
            $user = $this->users->findOrCreate($phone, $first, $last, true);
            $this->bookings->book($a, $user, $groups[0]->startsAt, $first, $last); // первая группа заполнена
            if ($i < 2) {
                $this->bookings->book($a, $user, $groups[1]->startsAt, $first, $last);
                $this->bookings->book($a, $user, $solos[$i]->startsAt, $first, $last);
            }
        }
        $other = array_values(array_filter(array_merge(...array_values($this->availability->window($b->getId()))), static fn ($s) => $s->isBookable()));
        $this->bookings->book($b, $this->users->find('+79990000011'), $other[2]->startsAt, 'Мария', 'Котова');

        $io->success('Готово. Вход по телефону, код из OTP_TEST_CODE.');
        $io->table(['Кто', 'Телефон', 'Ссылка'], [
            ['Администратор «Ритм»', '+7 999 000-00-01', '/c/'.$a->getCode()],
            ['Администратор «Север»', '+7 999 000-00-02', '/c/'.$b->getCode()],
            ['Клиент с записями к обоим', '+7 999 000-00-11', '/my'],
        ]);

        return Command::SUCCESS;
    }

    private function calendar(string $phone, string $first, string $last, string $name, array $intervals): Calendar
    {
        $user = $this->users->findOrCreate($phone, $first, $last, true);
        $calendar = $user->getCalendar() ?? new Calendar($user, $name);
        $this->em->persist($calendar);
        $this->em->flush();
        $this->schedule->save($calendar, ['business_name' => $name, 'timezone' => 'Europe/Moscow', 'horizon' => 14, 'intervals' => $intervals]);

        return $calendar;
    }
}

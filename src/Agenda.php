<?php

namespace GlpiPlugin\Tecnicomovel;

use Planning;
use Session;
use Ticket;
use TicketTask;

/**
 * Tarefas de chamados planejadas para o técnico: as atrasadas, as de hoje e as dos próximos dias.
 */
final class Agenda
{
    private const DAYS     = 7;
    private const WEEKDAYS = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];

    /** @return array<string, array{title: string, date: string, visits: array<int, array<string, mixed>>}> por dia */
    public static function days(): array
    {
        $today = date('Y-m-d', strtotime($_SESSION['glpi_currenttime']));
        // "Hoje" aparece sempre, mesmo vazio.
        $late  = ['title' => 'Atrasadas', 'date' => '', 'visits' => []];
        $days  = [$today => self::day($today, $today)];

        foreach (self::tasks($today) as $task) {
            $visit = self::visit($task);
            if ($task->fields['end'] < "$today 00:00:00") {
                $late['visits'][] = $visit;
                continue;
            }
            // Tarefa de vários dias que já começou conta como de hoje.
            $date = max($today, substr($task->fields['begin'], 0, 10));
            $days[$date] ??= self::day($date, $today);
            $days[$date]['visits'][] = $visit;
        }
        return ($late['visits'] === [] ? [] : ['late' => $late]) + $days;
    }

    /** @return TicketTask[] em ordem de horário */
    private static function tasks(string $today): array
    {
        global $DB;

        $table = TicketTask::getTable();
        $rows  = $DB->request([
            'SELECT'     => "$table.id",
            'FROM'       => $table,
            'INNER JOIN' => ['glpi_tickets' => ['ON' => ['glpi_tickets' => 'id', $table => 'tickets_id']]],
            'WHERE'      => [
                "$table.users_id_tech"    => (int) Session::getLoginUserID(),
                "$table.begin"            => ['<', date('Y-m-d 00:00:00', strtotime("$today +" . self::DAYS . ' days'))],
                'glpi_tickets.is_deleted' => 0,
                'OR'                      => [
                    // O que falta fazer só interessa enquanto o chamado está em aberto.
                    ['NOT' => ["$table.state" => Planning::DONE], 'glpi_tickets.status' => Ticket::getNotSolvedStatusArray(), "$table.end" => ['>=', "$today 00:00:00"]],
                    ["$table.state" => Planning::TODO, 'glpi_tickets.status' => Ticket::getNotSolvedStatusArray(), "$table.end" => ['<', "$today 00:00:00"]],
                    ["$table.state" => Planning::DONE, "$table.end" => ['>=', "$today 00:00:00"]],
                ],
            ],
            'ORDER'      => ["$table.begin", "$table.id"],
        ]);

        $tasks = [];
        foreach ($rows as $row) {
            $task = new TicketTask();
            if ($task->can((int) $row['id'], READ)) {
                $tasks[] = $task;
            }
        }
        return $tasks;
    }

    /** @return array<string, mixed> */
    private static function visit(TicketTask $task): array
    {
        $fields = $task->fields;
        $ticket = new Ticket();
        $ticket->getFromDB($fields['tickets_id']);
        $begin    = strtotime($fields['begin']);
        $end      = strtotime($fields['end']);
        $same_day = date('Y-m-d', $begin) === date('Y-m-d', $end);
        $past     = $fields['begin'] < substr($_SESSION['glpi_currenttime'], 0, 10);

        return [
            'ticket'     => TicketList::card($ticket),
            'url'        => Url::ticket((int) $fields['tickets_id']) . '#tarefa-' . (int) $fields['id'],
            'text'       => Text::fromHtml((string) $fields['content']),
            'begin'      => date('H:i', $begin),
            'end'        => date($same_day ? 'H:i' : 'd/m H:i', $end),
            'begin_date' => $past ? date('d/m', $begin) : '',
            'done'       => (int) $fields['state'] === Planning::DONE,
            'late'       => (int) $fields['state'] === Planning::TODO && $fields['end'] < $_SESSION['glpi_currenttime'],
            'directions' => Place::directions((int) $ticket->fields['locations_id']),
        ];
    }

    /** @return array{title: string, date: string, visits: array<int, array<string, mixed>>} */
    private static function day(string $date, string $today): array
    {
        $time    = strtotime($date);
        $weekday = self::WEEKDAYS[(int) date('w', $time)];
        $title   = match ($date) {
            $today                                        => 'Hoje',
            date('Y-m-d', strtotime("$today +1 day")) => 'Amanhã',
            default                                       => '',
        };
        return [
            'title'  => $title !== '' ? $title : $weekday,
            'date'   => ($title !== '' ? "$weekday, " : '') . date('d/m', $time),
            'visits' => [],
        ];
    }
}

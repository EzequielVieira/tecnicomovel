<?php

namespace GlpiPlugin\Tecnicomovel;

use Dropdown;
use Glpi\Search\SearchEngine;
use Item_Ticket;
use Session;
use Ticket;
use CommonITILActor;

/**
 * Fila do técnico. Usa o motor de busca do GLPI, que já aplica entidades e permissões.
 */
final class TicketList
{
    public const PAGE_SIZE = 20;

    public const QUEUES = [
        'meus'  => 'Meus',
        'grupo' => 'Grupo',
        'novos' => 'Novos',
        'todos' => 'Todos',
    ];

    public const SECTIONS = [
        'meus'  => 'Atribuídos a mim',
        'grupo' => 'Do meu grupo',
        'novos' => 'Sem técnico',
        'todos' => 'Todos os chamados',
    ];

    public const SITUATIONS = [
        'abertos'      => 'Em aberto',
        'pendentes'    => 'Pendentes',
        'solucionados' => 'Solucionados',
        'fechados'     => 'Fechados',
    ];

    public const SORTS = [
        'recentes'   => 'Mais recentes',
        'antigos'    => 'Mais antigos',
        'prioridade' => 'Maior prioridade',
    ];

    // Opções de pesquisa do Ticket no GLPI.
    private const SO_TITLE      = 1;
    private const SO_ID         = 2;
    private const SO_PRIORITY   = 3;
    private const SO_REQUESTER  = 4;
    public const SO_TECHNICIAN  = 5;
    public const SO_TECH_GROUP  = 8;
    private const SO_STATUS     = 12;
    private const SO_DATE       = 15;
    private const SO_CONTENT    = 21;

    /** @return array{cards: array<int, array<string, mixed>>, total: int} */
    public static function fetch(string $queue, string $situation, string $sort, int $priority, string $text, int $start = 0): array
    {
        // A busca por texto ignora fila e situação: quem procura um chamado quer achá-lo onde estiver.
        $criteria = $text !== ''
            ? [self::textCriteria($text)]
            : self::queueCriteria($queue, $situation);
        if ($criteria === null) {
            return ['cards' => [], 'total' => 0];
        }
        if ($priority > 0) {
            $criteria[] = self::criterion(self::SO_PRIORITY, 'equals', $priority);
        }

        [$columns, $orders] = match ($sort) {
            'recentes' => [[self::SO_DATE], ['DESC']],
            'antigos'  => [[self::SO_DATE], ['ASC']],
            default    => [[self::SO_PRIORITY, self::SO_DATE], ['DESC', 'ASC']],
        };
        $data = self::search($criteria, $start, self::PAGE_SIZE, $columns, $orders);

        $cards = [];
        foreach ($data['rows'] ?? [] as $row) {
            $ticket = new Ticket();
            if ($ticket->getFromDB((int) $row['id'])) {
                $cards[] = self::card($ticket);
            }
        }
        return ['cards' => $cards, 'total' => (int) ($data['totalcount'] ?? 0)];
    }

    /** @return array<string, int> quantidade em aberto em cada fila */
    public static function counts(): array
    {
        $counts = [];
        foreach (array_keys(self::QUEUES) as $queue) {
            $criteria       = self::queueCriteria($queue, 'abertos');
            $counts[$queue] = $criteria === null
                ? 0
                : (int) (self::search($criteria, 0, 1, [self::SO_ID], ['ASC'])['totalcount'] ?? 0);
        }
        return $counts;
    }

    /** @return array<string, mixed> */
    public static function card(Ticket $ticket): array
    {
        $fields    = $ticket->fields;
        $status    = (int) $fields['status'];
        $requester = '';
        foreach ($ticket->getUsers(CommonITILActor::REQUESTER) as $actor) {
            $requester = $actor['users_id'] > 0 ? getUserName($actor['users_id']) : (string) $actor['alternative_email'];
            break;
        }
        // Na preventiva, o que importa é o equipamento; o primeiro basta para reconhecer.
        $equipment = '';
        $links     = (new Item_Ticket())->find(['tickets_id' => $fields['id']], ['id ASC']);
        foreach ($links as $link) {
            $item = getItemForItemtype($link['itemtype']);
            if ($item !== false && $item->getFromDB($link['items_id'])) {
                $equipment = $item->getName() . (count($links) > 1 ? ' +' . (count($links) - 1) : '');
                break;
            }
        }
        $form = TemplateFormsBridge::status((int) $fields['id']);

        return [
            'id'           => (int) $fields['id'],
            'url'          => Url::ticket((int) $fields['id']),
            'name'         => $fields['name'],
            'status_key'   => Ticket::getStatusKey($status),
            'status'       => self::statusName($status),
            'priority'     => (int) $fields['priority'],
            'priority_name' => Ticket::getPriorityName($fields['priority']),
            'requester'    => $requester,
            'initials'     => Text::initials($requester),
            'location'     => $fields['locations_id'] > 0 ? Dropdown::getDropdownName('glpi_locations', $fields['locations_id']) : '',
            'ago'          => Text::ago($fields['date']),
            'date'         => Text::dateTime($fields['date']),
            'late'         => self::isLate($ticket),
            'due'          => $ticket->isSolved(true) || empty($fields['time_to_resolve']) ? '' : date('d/m H:i', (int) strtotime($fields['time_to_resolve'])),
            'equipment'    => $equipment,
            'form'         => $form === null ? null : [
                'answered'   => $form['answered'],
                'total'      => $form['total'],
                'pending'    => $ticket->isSolved(true) ? 0 : count($form['pending']),
                'nonconform' => count($form['nonconform']),
            ],
        ];
    }

    /** Nome curto: "Em atendimento (atribuído)" não cabe na etiqueta. */
    public static function statusName(int $status): string
    {
        return match ($status) {
            Ticket::ASSIGNED => 'Em atendimento',
            Ticket::PLANNED  => 'Planejado',
            default          => Ticket::getStatus($status),
        };
    }

    public static function isLate(Ticket $ticket): bool
    {
        return !empty($ticket->fields['time_to_resolve'])
            && !$ticket->isSolved(true)
            && $ticket->fields['time_to_resolve'] < $_SESSION['glpi_currenttime'];
    }

    /** @return array<int, array<string, mixed>>|null null quando a fila é vazia por definição */
    private static function queueCriteria(string $queue, string $situation): ?array
    {
        $status = match ($situation) {
            'pendentes'    => Ticket::WAITING,
            'solucionados' => Ticket::SOLVED,
            'fechados'     => Ticket::CLOSED,
            default        => 'notold',
        };
        if ($queue === 'novos') {
            return [self::criterion(self::SO_STATUS, 'equals', Ticket::INCOMING)];
        }

        $criteria = [self::criterion(self::SO_STATUS, 'equals', $status)];
        if ($queue === 'meus') {
            $criteria[] = self::criterion(self::SO_TECHNICIAN, 'equals', (int) Session::getLoginUserID());
        } elseif ($queue === 'grupo') {
            // Sem grupos, o critério "mygroups" do GLPI é ignorado e traria todos os chamados.
            if (($_SESSION['glpigroups'] ?? []) === []) {
                return null;
            }
            $criteria[] = self::criterion(self::SO_TECH_GROUP, 'equals', 'mygroups');
        }
        return $criteria;
    }

    /** @return array<string, mixed> */
    private static function textCriteria(string $text): array
    {
        $number = ltrim($text, '#');
        $any    = [
            self::criterion(self::SO_TITLE, 'contains', $text),
            self::criterion(self::SO_CONTENT, 'contains', $text, 'OR'),
            self::criterion(self::SO_REQUESTER, 'contains', $text, 'OR'),
        ];
        if (ctype_digit($number)) {
            $any[] = self::criterion(self::SO_ID, 'equals', (int) $number, 'OR');
        }
        return ['link' => 'AND', 'criteria' => $any];
    }

    /** @return array<string, mixed> */
    private static function criterion(int $field, string $type, int|string $value, string $link = 'AND'): array
    {
        return ['link' => $link, 'field' => $field, 'searchtype' => $type, 'value' => $value];
    }

    /**
     * @param array<int, array<string, mixed>> $criteria
     * @param int[]                            $sort
     * @param string[]                         $order
     * @return array<string, mixed>
     */
    private static function search(array $criteria, int $start, int $limit, array $sort, array $order): array
    {
        return SearchEngine::getData(Ticket::class, [
            'criteria'   => $criteria,
            'start'      => $start,
            'list_limit' => $limit,
            'sort'       => $sort,
            'order'      => $order,
            'is_deleted' => 0,
            'as_map'     => 0,
        ], [self::SO_ID])['data'] ?? [];
    }
}

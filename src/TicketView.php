<?php

namespace GlpiPlugin\Tecnicomovel;

use CommonITILActor;
use Document_Item;
use Dropdown;
use Glpi\RichText\RichText;
use Item_Ticket;
use ITILFollowup;
use ITILSolution;
use Log;
use Planning;
use Session;
use Ticket;
use TicketTask;
use User;

/**
 * Dados da tela de um chamado. Quem decide o que aparece é sempre o GLPI.
 */
final class TicketView
{
    private const KINDS = [
        ITILFollowup::class => 'followup',
        TicketTask::class   => 'task',
        ITILSolution::class => 'solution',
        Document_Item::class => 'document',
        'TicketValidation'  => 'validation',
    ];

    /** @return array<string, bool> o que o usuário atual pode fazer neste chamado */
    public static function permissions(Ticket $ticket): array
    {
        $id      = (int) $ticket->getID();
        $open    = !$ticket->isDeleted() && !$ticket->isClosed();
        $link    = ['itemtype' => Ticket::class, 'items_id' => $id];
        $task_in = ['tickets_id' => $id];

        return [
            'followup' => $open && (new ITILFollowup())->can(-1, CREATE, $link),
            'task'     => $open && (new TicketTask())->can(-1, CREATE, $task_in),
            'solve'    => $open && !$ticket->isSolved() && $ticket->canSolve(),
            'attach'   => $open && $ticket->canAddItem('Document'),
            'assume'   => $open && $ticket->canAssignToMe()
                && !$ticket->isUser(CommonITILActor::ASSIGN, Session::getLoginUserID()),
            'link'     => $open && $ticket->canAddItem(Item_Ticket::class),
            'answer'   => TemplateFormsBridge::canAnswer($ticket),
            'private_followup' => Session::haveRight(ITILFollowup::$rightname, ITILFollowup::SEEPRIVATE),
            'private_task'     => Session::haveRight(TicketTask::$rightname, TicketTask::SEEPRIVATE),
        ];
    }

    /** @return array<string, mixed> */
    public static function details(Ticket $ticket): array
    {
        $fields = $ticket->fields;
        return [
            'id'         => (int) $fields['id'],
            'name'       => $fields['name'],
            'content'    => self::html($fields['content']),
            'type'       => Ticket::getTicketTypeName($fields['type']),
            'status'     => Ticket::getStatus($fields['status']),
            'status_short' => TicketList::statusName((int) $fields['status']),
            'status_key' => Ticket::getStatusKey((int) $fields['status']),
            'priority'   => (int) $fields['priority'],
            'priority_name' => Ticket::getPriorityName($fields['priority']),
            'entity'     => Dropdown::getDropdownName('glpi_entities', $fields['entities_id']),
            'category'   => $fields['itilcategories_id'] > 0 ? Dropdown::getDropdownName('glpi_itilcategories', $fields['itilcategories_id']) : '',
            'locations_id' => (int) $fields['locations_id'],
            'location'   => $fields['locations_id'] > 0 ? Dropdown::getDropdownName('glpi_locations', $fields['locations_id']) : '',
            'directions' => Place::directions((int) $fields['locations_id']),
            'ago'        => Text::ago($fields['date']),
            'opened'     => Text::dateTime($fields['date']),
            'due'        => Text::dateTime($fields['time_to_resolve']),
            'solved'     => Text::dateTime($fields['solvedate']),
            'late'       => TicketList::isLate($ticket),
            'requesters' => self::people($ticket, CommonITILActor::REQUESTER),
            'assigned'   => self::people($ticket, CommonITILActor::ASSIGN),
            'equipment'  => self::equipment($ticket),
        ];
    }

    /** @return array<int, array{name: string, initials: string, phone: string, is_group: bool}> */
    private static function people(Ticket $ticket, int $type): array
    {
        $people = [];
        foreach ($ticket->getUsers($type) as $actor) {
            $user  = new User();
            $phone = '';
            if ($actor['users_id'] > 0 && $user->getFromDB($actor['users_id'])) {
                $phone = $user->fields['mobile'] ?: ($user->fields['phone'] ?: $user->fields['phone2']);
            }
            $name     = $actor['users_id'] > 0 ? getUserName($actor['users_id']) : (string) $actor['alternative_email'];
            $people[] = [
                'name'     => $name,
                'initials' => Text::initials($name),
                'phone'    => (string) $phone,
                'is_group' => false,
            ];
        }
        foreach ($ticket->getGroups($type) as $actor) {
            $name     = Dropdown::getDropdownName('glpi_groups', $actor['groups_id']);
            $people[] = ['name' => $name, 'initials' => Text::initials($name), 'phone' => '', 'is_group' => true];
        }
        return $people;
    }

    /** @return array<int, array<string, mixed>> */
    public static function equipment(Ticket $ticket): array
    {
        $list = [];
        foreach ((new Item_Ticket())->find(['tickets_id' => $ticket->getID()]) as $row) {
            $item = getItemForItemtype($row['itemtype']);
            if ($item === false || !$item->getFromDB($row['items_id'])) {
                continue;
            }
            $entry = Equipment::describe($item);
            // Sem permissão para abrir a ficha, mostra só o nome.
            if (Equipment::load($row['itemtype'], (int) $row['items_id']) === null) {
                $entry['url'] = '';
            }
            $list[] = $entry;
        }
        return $list;
    }

    /**
     * Linha do tempo, do mais recente para o mais antigo.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function timeline(Ticket $ticket): array
    {
        $entries = [];
        foreach ($ticket->getTimelineItems(['with_logs' => false, 'sort_by_date_desc' => true]) as $row) {
            $kind = self::KINDS[$row['type']] ?? null;
            if ($kind === null) {
                continue;
            }
            $item  = $row['item'];
            $date  = $item['date'] ?? $item['date_creation'] ?? null;
            $entry = [
                'kind'       => $kind,
                'id'         => (int) $item['id'],
                'author'     => ($item['users_id'] ?? 0) > 0 ? getUserName($item['users_id']) : 'Automático',
                'mine'       => (int) ($item['users_id'] ?? 0) === (int) Session::getLoginUserID(),
                'when'       => (string) $date,
                'ago'        => Text::ago($date),
                'date'       => Text::dateTime($date),
                'private'    => !empty($item['is_private']),
                'content'    => $kind === 'document' ? '' : self::html(
                    ($item['content'] ?? '') . ($item['comment_submission'] ?? '') . ($item['comment_validation'] ?? '')
                ),
                'documents'  => array_map(
                    static fn(array $doc): array => self::document($doc, $ticket),
                    $kind === 'document' ? [$row] : ($row['documents'] ?? [])
                ),
            ];
            if ($kind === 'task') {
                $entry['duration']         = Text::duration((int) $item['actiontime']);
                $entry['seconds']          = (int) $item['actiontime'];
                $entry['has_state']        = in_array((int) $item['state'], [Planning::TODO, Planning::DONE], true);
                $entry['done']             = (int) $item['state'] === Planning::DONE;
                // O GLPI 11.0.6 não informa can_change_state: lá vale a permissão de editar a tarefa.
                $entry['can_change_state'] = ($item['can_change_state'] ?? $item['can_edit']) && $entry['has_state'];
                $entry['planned']          = Text::period($item['begin'], $item['end']);
                $entry['technician']       = $item['users_id_tech'] > 0 ? getUserName($item['users_id_tech']) : '';
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * Linha do tempo com os marcos do chamado: abertura e atribuições.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function history(Ticket $ticket): array
    {
        global $DB;

        $events = [];
        $rows   = $DB->request([
            'SELECT' => ['date_mod', 'id_search_option', 'new_value'],
            'FROM'   => Log::getTable(),
            'WHERE'  => [
                'itemtype'         => Ticket::class,
                'items_id'         => $ticket->getID(),
                'linked_action'    => Log::HISTORY_ADD_RELATION,
                'id_search_option' => [TicketList::SO_TECHNICIAN, TicketList::SO_TECH_GROUP],
            ],
            'ORDER'  => 'id DESC',
        ]);
        foreach ($rows as $row) {
            // O GLPI grava "Nome (id)".
            if (preg_match('/^(.+) \((\d+)\)$/su', (string) $row['new_value'], $match) !== 1) {
                continue;
            }
            $me       = (int) $row['id_search_option'] === TicketList::SO_TECHNICIAN && (int) $match[2] === (int) Session::getLoginUserID();
            $events[] = self::event('Atribuído a ' . ($me ? 'você' : $match[1]), $row['date_mod']);
        }

        $entries = array_merge(self::timeline($ticket), $events);
        usort($entries, static fn(array $a, array $b): int => $b['when'] <=> $a['when']);

        $author    = (int) $ticket->fields['users_id_recipient'];
        $entries[] = self::event(
            $author > 0 ? 'Chamado aberto por ' . getUserName($author) : 'Chamado aberto automaticamente',
            $ticket->fields['date']
        );
        return $entries;
    }

    /** @return array<string, mixed> */
    private static function event(string $title, string $date): array
    {
        return [
            'kind'      => 'event',
            'title'     => $title,
            'when'      => $date,
            'ago'       => Text::ago($date),
            'date'      => Text::dateTime($date),
            'private'   => false,
            'content'   => '',
            'documents' => [],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{name: string, url: string, is_image: bool, path: string}
     */
    private static function document(array $row, Ticket $ticket): array
    {
        $item = $row['item'];
        return [
            'id'       => (int) $item['id'],
            'name'     => (string) ($item['filename'] ?: $item['name']),
            'url'      => Url::document((int) $item['id'], (int) $ticket->getID()),
            'is_image' => (bool) $row['_is_image'],
            'path'     => GLPI_DOC_DIR . '/' . $item['filepath'],
        ];
    }

    private static function html(?string $content): string
    {
        return RichText::getEnhancedHtml($content, ['text_maxsize' => 0]);
    }
}
